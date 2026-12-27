<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine;

use App\Entity\AccessToken;
use App\Entity\User;
use App\Event\UserPasswordChangedEvent;
use App\Mail\SecurityNotificationMailer;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Informs users via email about security relevant changes of their account:
 * - changed email address
 * - changed username
 * - activated two-factor authentication (TOTP)
 * - deactivated two-factor authentication (TOTP)
 * - created API token
 * - deleted API token
 * - changed password (via UserPasswordChangedEvent, the password column changes also when re-hashing during login)
 *
 * Changes are collected while flushing and the emails are only sent after the data was successfully stored.
 * The emails are always sent to the affected user, not to the user who made the change.
 *
 * Does intentionally NOT implement DataSubscriberInterface, it must never be deactivated.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class SecurityNotificationSubscriber implements EventSubscriber
{
    /**
     * @var array<int, array{0: User, 1: string, 2: string}>
     */
    private array $emailChanges = [];
    /**
     * @var array<int, array{0: User, 1: string}>
     */
    private array $usernameChanges = [];
    /**
     * @var array<int, User>
     */
    private array $totpEnabled = [];
    /**
     * @var array<int, User>
     */
    private array $totpDisabled = [];
    /**
     * @var array<int, AccessToken>
     */
    private array $createdTokens = [];
    /**
     * @var array<int, AccessToken>
     */
    private array $deletedTokens = [];

    public function __construct(
        private readonly SecurityNotificationMailer $mailer,
        private readonly LoggerInterface $logger,
    )
    {
    }

    public function getSubscribedEvents(): array
    {
        return [
            Events::onFlush,
            Events::postFlush,
        ];
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // a previous flush might have failed: never send notifications for changes that were not stored
        $this->reset();

        $uow = $args->getObjectManager()->getUnitOfWork();

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof User) {
                continue;
            }

            $changeSet = $uow->getEntityChangeSet($entity);
            $id = spl_object_id($entity);

            if (\array_key_exists('email', $changeSet)) {
                $previous = $changeSet['email'][0];
                $new = $changeSet['email'][1];
                if (\is_string($previous) && $previous !== '' && \is_string($new) && mb_strtolower($previous) !== mb_strtolower($new)) {
                    $this->emailChanges[$id] = [$entity, $previous, $new];
                }
            }

            if (\array_key_exists('username', $changeSet)) {
                $previous = $changeSet['username'][0];
                $new = $changeSet['username'][1];
                // case-only changes are ignored, e.g. LDAP might sync the username in a different spelling
                if (\is_string($previous) && $previous !== '' && \is_string($new) && mb_strtolower($previous) !== mb_strtolower($new)) {
                    $this->usernameChanges[$id] = [$entity, $previous];
                }
            }

            if (\array_key_exists('totpEnabled', $changeSet)) {
                $previous = (bool) $changeSet['totpEnabled'][0];
                $new = (bool) $changeSet['totpEnabled'][1];
                if (!$previous && $new) {
                    $this->totpEnabled[$id] = $entity;
                } elseif ($previous && !$new) {
                    $this->totpDisabled[$id] = $entity;
                }
            }
        }

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            // tokens of new users (e.g. fixtures) do not need a notification
            if ($entity instanceof AccessToken && !$uow->isScheduledForInsert($entity->getUser())) {
                $this->createdTokens[spl_object_id($entity)] = $entity;
            }
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            // tokens are removed together with their user, which then cannot be informed anymore
            if ($entity instanceof AccessToken && !$uow->isScheduledForDelete($entity->getUser())) {
                $this->deletedTokens[spl_object_id($entity)] = $entity;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $emailChanges = $this->emailChanges;
        $usernameChanges = $this->usernameChanges;
        $totpEnabled = $this->totpEnabled;
        $totpDisabled = $this->totpDisabled;
        $createdTokens = $this->createdTokens;
        $deletedTokens = $this->deletedTokens;

        // reset before sending, in case anything triggers another flush
        $this->reset();

        foreach ($emailChanges as [$user, $previousEmail, $newEmail]) {
            // one call per recipient: a rejected previous address must not prevent notifying the new one
            foreach ([$previousEmail, $newEmail] as $recipient) {
                $this->send(fn () => $this->mailer->sendEmailChanged($user, $previousEmail, $recipient));
            }
        }

        foreach ($usernameChanges as [$user, $previousUsername]) {
            $this->send(fn () => $this->mailer->sendUsernameChanged($user, $previousUsername));
        }

        foreach ($totpEnabled as $user) {
            $this->send(fn () => $this->mailer->sendTotpEnabled($user));
        }

        foreach ($totpDisabled as $user) {
            $this->send(fn () => $this->mailer->sendTotpDisabled($user));
        }

        foreach ($createdTokens as $accessToken) {
            $this->send(fn () => $this->mailer->sendAccessTokenCreated($accessToken));
        }

        foreach ($deletedTokens as $accessToken) {
            $this->send(fn () => $this->mailer->sendAccessTokenDeleted($accessToken));
        }
    }

    /**
     * The event is dispatched after the user was successfully stored.
     */
    #[AsEventListener]
    public function onPasswordChanged(UserPasswordChangedEvent $event): void
    {
        $this->send(fn () => $this->mailer->sendPasswordChanged($event->getUser()));
    }

    private function send(callable $callback): void
    {
        try {
            $callback();
        } catch (\Exception $ex) {
            // the change was already saved: a failing mail transport must not break the request
            $this->logger->error('Failed sending security notification: ' . $ex->getMessage());
        }
    }

    private function reset(): void
    {
        $this->emailChanges = [];
        $this->usernameChanges = [];
        $this->totpEnabled = [];
        $this->totpDisabled = [];
        $this->createdTokens = [];
        $this->deletedTokens = [];
    }
}
