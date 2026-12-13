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
use App\Mail\SecurityNotificationMailer;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;

/**
 * Informs users via email about security relevant changes of their account:
 * - changed email address
 * - created API token
 * - deleted API token
 *
 * Changes are collected while flushing and the emails are only sent after the data was successfully stored.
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
            if (!\array_key_exists('email', $changeSet)) {
                continue;
            }

            $previous = $changeSet['email'][0];
            $new = $changeSet['email'][1];
            if (!\is_string($previous) || $previous === '' || !\is_string($new) || mb_strtolower($previous) === mb_strtolower($new)) {
                continue;
            }

            $this->emailChanges[spl_object_id($entity)] = [$entity, $previous, $new];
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

        foreach ($createdTokens as $accessToken) {
            $this->send(fn () => $this->mailer->sendAccessTokenCreated($accessToken));
        }

        foreach ($deletedTokens as $accessToken) {
            $this->send(fn () => $this->mailer->sendAccessTokenDeleted($accessToken));
        }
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
        $this->createdTokens = [];
        $this->deletedTokens = [];
    }
}
