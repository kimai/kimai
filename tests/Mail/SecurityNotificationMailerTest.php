<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Mail;

use App\Entity\AccessToken;
use App\Entity\User;
use App\Event\EmailEvent;
use App\Event\EmailPasswordResetEvent;
use App\Event\UserEmailEvent;
use App\Mail\SecurityNotificationMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(SecurityNotificationMailer::class)]
class SecurityNotificationMailerTest extends TestCase
{
    /**
     * @var array<object>
     */
    private array $events = [];

    /**
     * @param array<string> $trustedHosts
     */
    private function getSut(
        ?EventDispatcherInterface $dispatcher = null,
        ?UrlGeneratorInterface $urlGenerator = null,
        ?RequestStack $requestStack = null,
        array $trustedHosts = []
    ): SecurityNotificationMailer
    {
        if ($dispatcher === null) {
            $dispatcher = $this->createMock(EventDispatcherInterface::class);
            $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
                $this->events[] = $event;

                return $event;
            });
        }

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(function (string $id, array $parameters, ?string $domain, ?string $locale): string {
            return $domain . ':' . $id . ':' . $locale;
        });

        return new SecurityNotificationMailer(
            $dispatcher,
            $translator,
            $urlGenerator ?? $this->createUrlGenerator('localhost'),
            $requestStack ?? new RequestStack(),
            $trustedHosts
        );
    }

    private function createUrlGenerator(string $host, bool $fails = false): UrlGeneratorInterface
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('getContext')->willReturn(new RequestContext('', 'GET', $host));
        if ($fails) {
            $urlGenerator->method('generate')->willThrowException(new \RuntimeException('Untrusted host'));
        } else {
            $urlGenerator->method('generate')->willReturnCallback(function (string $route, array $parameters, int $referenceType) use ($host): string {
                self::assertEquals(UrlGeneratorInterface::ABSOLUTE_URL, $referenceType);

                return 'https://' . $host . '/' . $parameters['_locale'] . '/' . $route . '/' . $parameters['username'];
            });
        }

        return $urlGenerator;
    }

    private function getButtonUrl(): mixed
    {
        self::assertNotEmpty($this->events);
        $event = $this->events[0];
        self::assertTrue($event instanceof EmailEvent || $event instanceof UserEmailEvent);
        $email = $event->getEmail();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertArrayHasKey('button_url', $email->getContext());

        return $email->getContext()['button_url'];
    }

    private function createUser(bool $enabled = true): User
    {
        $user = new User();
        $user->setUserIdentifier('foo');
        $user->setEmail('new@example.com');
        $user->setLanguage('de');
        $user->setEnabled($enabled);

        return $user;
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getEmailChangedRecipients(): iterable
    {
        yield 'previous address' => ['old@example.com'];
        yield 'new address' => ['new@example.com'];
    }

    #[DataProvider('getEmailChangedRecipients')]
    public function testSendEmailChanged(string $recipient): void
    {
        $user = $this->createUser();

        $this->getSut()->sendEmailChanged($user, 'old@example.com', $recipient);

        // exactly one email per call, only to the given recipient
        self::assertCount(1, $this->events);
        $event = $this->events[0];
        self::assertInstanceOf(EmailEvent::class, $event);
        $email = $event->getEmail();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertEquals([new Address($recipient)], $email->getTo());
        self::assertCount(0, $email->getCc());
        self::assertCount(0, $email->getBcc());
        self::assertEquals('email:email_changed.subject:de', $email->getSubject());
        self::assertEquals('de', $email->getLocale());
        self::assertEquals('emails/email-changed.html.twig', $email->getHtmlTemplate());
        self::assertSame($user, $email->getContext()['user']);
        self::assertEquals('old@example.com', $email->getContext()['previous_email']);
        self::assertEquals('new@example.com', $email->getContext()['new_email']);
    }

    public function testSendEmailChangedRejectsOtherRecipients(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The recipient must be the previous or the new email address');

        try {
            $this->getSut()->sendEmailChanged($this->createUser(), 'old@example.com', 'attacker@example.com');
        } finally {
            self::assertCount(0, $this->events);
        }
    }

    public function testSendEmailChangedSkipsDisabledUser(): void
    {
        $this->getSut()->sendEmailChanged($this->createUser(false), 'old@example.com', 'old@example.com');

        self::assertCount(0, $this->events);
    }

    public function testSendEmailChangedSkipsEmptyPreviousEmail(): void
    {
        $this->getSut()->sendEmailChanged($this->createUser(), '', 'new@example.com');

        self::assertCount(0, $this->events);
    }

    public function testSendEmailChangedSkipsMissingNewEmail(): void
    {
        $user = $this->createUser();
        $user->setEmail(null);

        $this->getSut()->sendEmailChanged($user, 'old@example.com', 'old@example.com');

        self::assertCount(0, $this->events);
    }

    public function testSendUsernameChanged(): void
    {
        $user = $this->createUser();

        $this->getSut(urlGenerator: $this->createUrlGenerator('kimai.example.com'))->sendUsernameChanged($user, 'bar');

        $email = $this->assertUserEmail($user, 'username_changed', 'emails/username-changed.html.twig');
        self::assertEquals('bar', $email->getContext()['previous_username']);
        self::assertEquals('foo', $email->getContext()['new_username']);
        self::assertEquals('https://kimai.example.com/de/user_profile_edit/foo', $this->getButtonUrl());
    }

    public function testSendPasswordChanged(): void
    {
        $user = $this->createUser();

        $this->getSut(urlGenerator: $this->createUrlGenerator('kimai.example.com'))->sendPasswordChanged($user);

        $this->assertUserEmail($user, 'password_changed', 'emails/password-changed.html.twig');
        self::assertEquals('https://kimai.example.com/de/user_profile_password/foo', $this->getButtonUrl());
    }

    public function testSendTotpEnabled(): void
    {
        $user = $this->createUser();

        $this->getSut(urlGenerator: $this->createUrlGenerator('kimai.example.com'))->sendTotpEnabled($user);

        $this->assertUserEmail($user, 'totp_enabled', 'emails/totp-enabled.html.twig');
        self::assertEquals('https://kimai.example.com/de/user_profile_2fa/foo', $this->getButtonUrl());
    }

    public function testSendTotpDisabled(): void
    {
        $user = $this->createUser();

        $this->getSut(urlGenerator: $this->createUrlGenerator('kimai.example.com'))->sendTotpDisabled($user);

        $this->assertUserEmail($user, 'totp_disabled', 'emails/totp-disabled.html.twig');
        self::assertEquals('https://kimai.example.com/de/user_profile_2fa/foo', $this->getButtonUrl());
    }

    /**
     * The recipient is not set here, it is always the affected user (see UserEmailEvent).
     */
    private function assertUserEmail(User $user, string $translationPrefix, string $template): TemplatedEmail
    {
        self::assertCount(1, $this->events);
        $event = $this->events[0];
        self::assertInstanceOf(UserEmailEvent::class, $event);
        self::assertSame($user, $event->getUser());
        $email = $event->getEmail();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertCount(0, $email->getTo());
        self::assertEquals('email:' . $translationPrefix . '.subject:de', $email->getSubject());
        self::assertEquals('de', $email->getLocale());
        self::assertEquals($template, $email->getHtmlTemplate());
        self::assertSame($user, $email->getContext()['user']);

        return $email;
    }

    public function testSendAccessTokenCreated(): void
    {
        $user = $this->createUser();
        $token = new AccessToken($user, 'secret-token');
        $token->setName('My token');

        $this->getSut()->sendAccessTokenCreated($token);

        self::assertCount(1, $this->events);
        $event = $this->events[0];
        self::assertInstanceOf(UserEmailEvent::class, $event);
        self::assertSame($user, $event->getUser());
        $email = $event->getEmail();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertEquals('email:access_token_created.subject:de', $email->getSubject());
        self::assertEquals('emails/access-token-created.html.twig', $email->getHtmlTemplate());
        self::assertEquals('My token', $email->getContext()['token_name']);
        self::assertStringNotContainsString('secret-token', serialize($email->getContext()));
    }

    public function testSendAccessTokenDeleted(): void
    {
        $user = $this->createUser();
        $token = new AccessToken($user, 'secret-token');
        $token->setName('My token');

        $this->getSut()->sendAccessTokenDeleted($token);

        self::assertCount(1, $this->events);
        $event = $this->events[0];
        self::assertInstanceOf(UserEmailEvent::class, $event);
        self::assertSame($user, $event->getUser());
        $email = $event->getEmail();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertEquals('email:access_token_deleted.subject:de', $email->getSubject());
        self::assertEquals('emails/access-token-deleted.html.twig', $email->getHtmlTemplate());
        self::assertEquals('My token', $email->getContext()['token_name']);
    }

    public function testSendPasswordReset(): void
    {
        $user = $this->createUser();
        $user->setAlias('Super User');

        $this->getSut()->sendPasswordReset($user, 'https://www.example.com/login-link');

        // the first event allows to modify the email, the second one sends it
        self::assertCount(2, $this->events);
        $event = $this->events[0];
        self::assertInstanceOf(EmailPasswordResetEvent::class, $event);
        self::assertSame($user, $event->getUser());
        $email = $event->getEmail();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertEquals([new Address('new@example.com')], $email->getTo());
        self::assertEquals('email:reset.subject:de', $email->getSubject());
        self::assertEquals('de', $email->getLocale());
        self::assertEquals('emails/password-reset.html.twig', $email->getHtmlTemplate());
        self::assertSame($user, $email->getContext()['user']);
        self::assertEquals('Super User', $email->getContext()['username']);
        self::assertEquals('https://www.example.com/login-link', $email->getContext()['confirmationUrl']);

        $event2 = $this->events[1];
        self::assertInstanceOf(UserEmailEvent::class, $event2);
        self::assertSame($user, $event2->getUser());
        self::assertSame($email, $event2->getEmail());
    }

    public function testSendPasswordResetSkipsMissingEmail(): void
    {
        $user = $this->createUser();
        $user->setEmail(null);

        $this->getSut()->sendPasswordReset($user, 'https://www.example.com/login-link');

        self::assertCount(0, $this->events);
    }

    public function testFailingTransportIsNotCaught(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->willThrowException(new \RuntimeException('Missing email "from" address'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing email "from" address');

        $this->getSut($dispatcher)->sendAccessTokenCreated(new AccessToken($this->createUser(), 'secret-token'));
    }

    public function testButtonUrlOnConsoleWithDefaultUri(): void
    {
        $this->getSut(null, $this->createUrlGenerator('kimai.example.com'))->sendEmailChanged($this->createUser(), 'old@example.com', 'new@example.com');

        self::assertEquals('https://kimai.example.com/de/user_profile_edit/foo', $this->getButtonUrl());
    }

    public function testNoButtonUrlOnConsoleWithoutDefaultUri(): void
    {
        $this->getSut()->sendEmailChanged($this->createUser(), 'old@example.com', 'new@example.com');

        self::assertNull($this->getButtonUrl());
    }

    public function testButtonUrlInRequestWithTrustedHosts(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());

        $this->getSut(null, $this->createUrlGenerator('kimai.example.com'), $requestStack, ['^kimai\\.example\\.com$'])->sendAccessTokenCreated(new AccessToken($this->createUser(), 'secret-token'));

        self::assertEquals('https://kimai.example.com/de/user_profile_api_token/foo', $this->getButtonUrl());
    }

    public function testNoButtonUrlInRequestWithoutTrustedHosts(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());

        // the host of the request could be manipulated
        $this->getSut(null, $this->createUrlGenerator('kimai.example.com'), $requestStack, [''])->sendAccessTokenDeleted(new AccessToken($this->createUser(), 'secret-token'));

        self::assertNull($this->getButtonUrl());
    }

    public function testNoButtonUrlIfUrlCannotBeGenerated(): void
    {
        $this->getSut(null, $this->createUrlGenerator('kimai.example.com', true))->sendAccessTokenDeleted(new AccessToken($this->createUser(), 'secret-token'));

        self::assertNull($this->getButtonUrl());
    }
}
