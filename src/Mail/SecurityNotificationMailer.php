<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Mail;

use App\Entity\AccessToken;
use App\Entity\User;
use App\Event\EmailEvent;
use App\Event\EmailPasswordResetEvent;
use App\Event\UserEmailEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends security related transactional emails, e.g. to inform users about changes of their account.
 *
 * Exceptions of the mail transport are not caught, the caller has to decide how to handle them.
 */
final class SecurityNotificationMailer
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly RequestStack $requestStack,
        /** @var array<string> */
        #[Autowire(param: 'kernel.trusted_hosts')]
        private readonly array $trustedHosts,
    )
    {
    }

    /**
     * Sends the "email changed" notification to one recipient, which must be the previous or the new address.
     *
     * Both addresses should be informed:
     * - the previous address, so the real owner gets informed if the account was taken over
     * - the new address, so its owner knows that this account is now linked to their address
     *   (e.g. before an SSO login is matched to the existing account via the email address)
     *
     * Call it once per recipient and handle failures separately: one email per recipient keeps the addresses
     * out of the email headers and a rejected address (e.g. the previous mailbox does not exist anymore)
     * does not prevent notifying the other one.
     *
     * @throws \InvalidArgumentException if the recipient is neither the previous nor the new address
     */
    public function sendEmailChanged(User $user, string $previousEmail, string $recipient): void
    {
        $newEmail = $user->getEmail();

        if (!$user->isEnabled() || $previousEmail === '' || $newEmail === null || $newEmail === '') {
            return;
        }

        if ($recipient !== $previousEmail && $recipient !== $newEmail) {
            throw new \InvalidArgumentException('The recipient must be the previous or the new email address');
        }

        $email = $this->createEmail($user, 'email_changed', 'emails/email-changed.html.twig', [
            'previous_email' => $previousEmail,
            'new_email' => $newEmail,
            'button_url' => $this->generateUserUrl('user_profile_edit', $user),
        ]);
        $email->to(new Address($recipient));

        $this->dispatch(new EmailEvent($email));
    }

    /**
     * Sends the "password forgotten" email, which contains the login link.
     */
    public function sendPasswordReset(User $user, string $loginLink): void
    {
        $address = $user->getEmail();
        if ($address === null || $address === '') {
            return;
        }

        $username = $user->getDisplayName();
        $language = $user->getLanguage();

        $email = (new TemplatedEmail())
            ->locale($language)
            ->to(new Address($address))
            ->subject(
                $this->translator->trans('reset.subject', ['%username%' => $username], 'email', $language)
            )
            ->htmlTemplate('emails/password-reset.html.twig')
            ->context([
                'user' => $user,
                'username' => $username,
                'confirmationUrl' => $loginLink,
            ])
        ;

        $event = new EmailPasswordResetEvent($user, $email);
        $this->dispatch($event);

        // this will send the email
        $this->dispatch(new UserEmailEvent($user, $event->getEmail()));
    }

    /**
     * Sends the "username changed" notification, which contains the previous and the new username.
     */
    public function sendUsernameChanged(User $user, string $previousUsername): void
    {
        $this->sendUserEmail($user, 'username_changed', 'emails/username-changed.html.twig', 'user_profile_edit', [
            'previous_username' => $previousUsername,
            'new_username' => $user->getUserIdentifier(),
        ]);
    }

    public function sendPasswordChanged(User $user): void
    {
        $this->sendUserEmail($user, 'password_changed', 'emails/password-changed.html.twig', 'user_profile_password');
    }

    public function sendTotpEnabled(User $user): void
    {
        $this->sendUserEmail($user, 'totp_enabled', 'emails/totp-enabled.html.twig', 'user_profile_2fa');
    }

    public function sendTotpDisabled(User $user): void
    {
        $this->sendUserEmail($user, 'totp_disabled', 'emails/totp-disabled.html.twig', 'user_profile_2fa');
    }

    public function sendAccessTokenCreated(AccessToken $accessToken): void
    {
        $this->sendAccessTokenEmail($accessToken, 'access_token_created', 'emails/access-token-created.html.twig');
    }

    public function sendAccessTokenDeleted(AccessToken $accessToken): void
    {
        $this->sendAccessTokenEmail($accessToken, 'access_token_deleted', 'emails/access-token-deleted.html.twig');
    }

    private function sendAccessTokenEmail(AccessToken $accessToken, string $translationPrefix, string $template): void
    {
        $this->sendUserEmail($accessToken->getUser(), $translationPrefix, $template, 'user_profile_api_token', [
            'token_name' => (string) $accessToken->getName(),
        ]);
    }

    /**
     * Sends an email to the affected user, independent of the user who made the change (e.g. an administrator).
     *
     * @param string $buttonRoute route to a page of the users profile, used for the optional button
     * @param array<string, mixed> $context
     */
    private function sendUserEmail(User $user, string $translationPrefix, string $template, string $buttonRoute, array $context = []): void
    {
        $email = $this->createEmail($user, $translationPrefix, $template, array_merge($context, [
            'button_url' => $this->generateUserUrl($buttonRoute, $user),
        ]));

        // the recipient is set by the mailer, which also skips disabled users or users without email
        $this->dispatch(new UserEmailEvent($user, $email));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function createEmail(User $user, string $translationPrefix, string $template, array $context): TemplatedEmail
    {
        $language = $user->getLanguage();

        return (new TemplatedEmail())
            ->locale($language)
            ->subject($this->translator->trans($translationPrefix . '.subject', [], 'email', $language))
            ->htmlTemplate($template)
            ->context(array_merge(['user' => $user], $context))
        ;
    }

    /**
     * Generates an absolute URL to a page of the users profile, which is used for the optional button.
     *
     * Returns null if no trustworthy URL can be generated:
     * - within a request, the host is taken from the request, which can only be trusted if TRUSTED_HOSTS is configured
     * - on the console, the host is taken from DEFAULT_URI, which is "localhost" if it is not configured
     */
    private function generateUserUrl(string $route, User $user): ?string
    {
        if ($this->requestStack->getMainRequest() !== null) {
            if (\count(array_filter($this->trustedHosts, fn (string $host): bool => $host !== '')) === 0) {
                return null;
            }
        } elseif ($this->urlGenerator->getContext()->getHost() === 'localhost') {
            return null;
        }

        try {
            return $this->urlGenerator->generate(
                $route,
                ['username' => $user->getUserIdentifier(), '_locale' => $user->getLanguage()],
                UrlGeneratorInterface::ABSOLUTE_URL
            );
        } catch (\Exception $ex) {
            // e.g. if the request host is not trusted: send the email without button
            return null;
        }
    }

    private function dispatch(EmailEvent|UserEmailEvent $event): void
    {
        $this->eventDispatcher->dispatch($event);
    }
}
