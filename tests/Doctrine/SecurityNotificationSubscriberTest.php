<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine;

use App\Doctrine\SecurityNotificationSubscriber;
use App\Entity\AccessToken;
use App\Entity\User;
use App\Event\EmailEvent;
use App\Event\UserEmailEvent;
use App\Event\UserPasswordChangedEvent;
use App\Mail\SecurityNotificationMailer;
use App\Repository\UserRepository;
use App\Tests\KernelTestTrait;
use App\User\UserService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(SecurityNotificationSubscriber::class)]
#[Group('integration')]
class SecurityNotificationSubscriberTest extends KernelTestCase
{
    use KernelTestTrait;

    private function save(object $entity): void
    {
        $this->getEntityManager()->persist($entity);
        $this->getEntityManager()->flush();
    }

    private function getSentEmail(): Email
    {
        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    public function testGetSubscribedEvents(): void
    {
        $mailer = new SecurityNotificationMailer(
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(TranslatorInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            new RequestStack(),
            []
        );
        $sut = new SecurityNotificationSubscriber($mailer, $this->createStub(LoggerInterface::class));
        $events = $sut->getSubscribedEvents();
        self::assertContainsEquals(Events::onFlush, $events);
        self::assertContainsEquals(Events::postFlush, $events);
    }

    public function testChangedEmailIsSentToPreviousAndNewAddress(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $previous = $user->getEmail();
        self::assertNotNull($previous);

        $user->setEmail('changed@example.com');
        $this->save($user);

        self::assertQueuedEmailCount(2);
        $recipients = [];
        foreach (self::getMailerMessages() as $email) {
            self::assertInstanceOf(Email::class, $email);
            $recipients = array_merge($recipients, $email->getTo());
            self::assertSame('E-mail address changed', $email->getSubject());
            $html = (string) $email->getHtmlBody();
            self::assertStringContainsString('changed@example.com', $html);
            self::assertStringContainsString($previous, $html);
            self::assertStringContainsString('If you did not make this change', $html);
        }
        self::assertEquals([new Address($previous), new Address('changed@example.com')], $recipients);
    }

    public function testChangedEmailCaseIsIgnored(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $user->setEmail(strtoupper((string) $user->getEmail()));
        $this->save($user);

        self::assertQueuedEmailCount(0);
    }

    public function testOtherUserChangesAreIgnored(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $user->setAlias('Foo Bar');
        $this->save($user);

        self::assertQueuedEmailCount(0);
    }

    public function testChangedEmailOfDisabledUserIsIgnored(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $user->setEnabled(false);
        $user->setEmail('changed@example.com');
        $this->save($user);

        self::assertQueuedEmailCount(0);
    }

    public function testChangedUsername(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $previous = $user->getUserIdentifier();

        $user->setUserIdentifier('renamed_user');
        $this->save($user);

        $email = $this->getSentEmail();
        self::assertEquals([new Address((string) $user->getEmail())], $email->getTo());
        self::assertSame('Username changed', $email->getSubject());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('from "' . $previous . '" to "renamed_user"', $html);
        self::assertStringContainsString('If you did not make this change', $html);
    }

    public function testChangedUsernameCaseIsIgnored(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $user->setUserIdentifier(strtoupper($user->getUserIdentifier()));
        $this->save($user);

        self::assertQueuedEmailCount(0);
    }

    public function testChangedUsernameAndEmailSendsBothNotifications(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $user->setUserIdentifier('renamed_user');
        $user->setEmail('changed@example.com');
        $this->save($user);

        self::assertQueuedEmailCount(3);
        $subjects = array_map(fn (RawMessage $email): ?string => $email instanceof Email ? $email->getSubject() : null, self::getMailerMessages());
        self::assertEquals(['E-mail address changed', 'E-mail address changed', 'Username changed'], $subjects);
    }

    public function testEnabledTotp(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        self::assertFalse($user->isTotpAuthenticationEnabled());

        $user->setTotpSecret('JBSWY3DPEHPK3PXP');
        $user->enableTotpAuthentication();
        $this->save($user);

        $email = $this->getSentEmail();
        self::assertEquals([new Address((string) $user->getEmail())], $email->getTo());
        self::assertSame('Two-factor authentication activated', $email->getSubject());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('Two-factor authentication (2FA) was activated', $html);
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $html);
    }

    public function testDisabledTotp(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $user->setTotpSecret('JBSWY3DPEHPK3PXP');
        $user->enableTotpAuthentication();
        $this->save($user);
        self::assertQueuedEmailCount(1);

        $user->disableTotpAuthentication();
        $this->save($user);

        self::assertQueuedEmailCount(2);
        $email = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $email);
        self::assertEquals([new Address((string) $user->getEmail())], $email->getTo());
        self::assertSame('Two-factor authentication deactivated', $email->getSubject());
        self::assertStringContainsString('Two-factor authentication (2FA) was deactivated', (string) $email->getHtmlBody());
    }

    public function testChangedTotpSecretWithoutStatusChangeIsIgnored(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $user->setTotpSecret('JBSWY3DPEHPK3PXP');
        $this->save($user);

        self::assertQueuedEmailCount(0);
    }

    public function testChangedPassword(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $userService = self::getContainer()->get(UserService::class);
        self::assertInstanceOf(UserService::class, $userService);

        $user->setPlainPassword('a-new-secret-password-1234');
        $userService->updateUser($user);

        $email = $this->getSentEmail();
        self::assertEquals([new Address((string) $user->getEmail())], $email->getTo());
        self::assertSame('Password changed', $email->getSubject());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('was changed', $html);
        self::assertStringNotContainsString('a-new-secret-password-1234', $html);
    }

    public function testRehashedPasswordIsIgnored(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $repository = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $repository);

        $repository->upgradePassword($user, '$2y$13$changedchangedchangedchangedchangedchangedchangedchangedchg');

        self::assertQueuedEmailCount(0);
    }

    public function testPasswordOfExternalUserIsIgnored(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);
        $userService = self::getContainer()->get(UserService::class);
        self::assertInstanceOf(UserService::class, $userService);

        // switching to LDAP sets a random password
        $user->setAuth(User::AUTH_LDAP);
        $userService->updateUser($user);

        self::assertQueuedEmailCount(0);
    }

    public function testPasswordChangedEventSendsEmailToAffectedUser(): void
    {
        $user = new User();
        $user->setUserIdentifier('foo');
        $user->setEmail('foo@example.com');
        $user->setEnabled(true);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->willReturnCallback(function (object $event) use ($user): UserEmailEvent {
            self::assertInstanceOf(UserEmailEvent::class, $event);
            self::assertSame($user, $event->getUser());

            return $event;
        });

        $sut = new SecurityNotificationSubscriber(
            new SecurityNotificationMailer($dispatcher, $this->createStub(TranslatorInterface::class), $this->createStub(UrlGeneratorInterface::class), new RequestStack(), []),
            $this->createStub(LoggerInterface::class)
        );
        $sut->onPasswordChanged(new UserPasswordChangedEvent($user));
    }

    public function testFailingTransportForPasswordChangedIsLogged(): void
    {
        $user = new User();
        $user->setUserIdentifier('foo');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->willThrowException(new \RuntimeException('Missing email "from" address'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Failed sending security notification: Missing email "from" address');

        $sut = new SecurityNotificationSubscriber(
            new SecurityNotificationMailer($dispatcher, $this->createStub(TranslatorInterface::class), $this->createStub(UrlGeneratorInterface::class), new RequestStack(), []),
            $logger
        );
        $sut->onPasswordChanged(new UserPasswordChangedEvent($user));
    }

    public function testCreatedAccessToken(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);

        $token = new AccessToken($user, 'a-very-secret-token-value');
        $token->setName('Testing token');
        $this->save($token);

        $email = $this->getSentEmail();
        self::assertEquals([new Address((string) $user->getEmail())], $email->getTo());
        self::assertSame('A new API token was created', $email->getSubject());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('Testing token', $html);
        self::assertStringNotContainsString('a-very-secret-token-value', $html);
    }

    public function testDeletedAccessToken(): void
    {
        self::bootKernel();
        $user = $this->getUserByRole(User::ROLE_USER);

        $token = new AccessToken($user, 'a-very-secret-token-value');
        $token->setName('Testing token');
        $this->save($token);
        self::assertQueuedEmailCount(1);

        $this->getEntityManager()->remove($token);
        $this->getEntityManager()->flush();

        self::assertQueuedEmailCount(2);
        $email = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $email);
        self::assertEquals([new Address((string) $user->getEmail())], $email->getTo());
        self::assertSame('An API token was deleted', $email->getSubject());
        self::assertStringContainsString('Testing token', (string) $email->getHtmlBody());
    }

    public function testAccessTokenOfNewUserIsIgnored(): void
    {
        self::bootKernel();
        $user = new User();
        $user->setUserIdentifier('new_user_with_token');
        $user->setEmail('new_user_with_token@example.com');
        $user->setEnabled(true);
        $user->setPassword('$2y$13$changedchangedchangedchangedchangedchangedchangedchangedchg');

        $token = new AccessToken($user, 'a-very-secret-token-value');
        $token->setName('Testing token');

        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->persist($token);
        $this->getEntityManager()->flush();

        self::assertQueuedEmailCount(0);
    }

    public function testFailingTransportIsLogged(): void
    {
        $user = new User();
        $user->setUserIdentifier('foo');
        $user->setEmail('foo@example.com');
        $user->setEnabled(true);
        $token = new AccessToken($user, 'a-very-secret-token-value');

        $uow = $this->createMock(UnitOfWork::class);
        $uow->method('getScheduledEntityUpdates')->willReturn([]);
        $uow->method('getScheduledEntityInsertions')->willReturn([$token]);
        $uow->method('getScheduledEntityDeletions')->willReturn([]);
        $uow->method('isScheduledForInsert')->willReturn(false);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($uow);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->willThrowException(new \RuntimeException('Missing email "from" address'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Failed sending security notification: Missing email "from" address');

        $sut = new SecurityNotificationSubscriber(
            new SecurityNotificationMailer($dispatcher, $this->createStub(TranslatorInterface::class), $this->createStub(UrlGeneratorInterface::class), new RequestStack(), []),
            $logger
        );
        $sut->onFlush(new OnFlushEventArgs($em));
        $sut->postFlush(new PostFlushEventArgs($em));
    }

    public function testRejectedPreviousAddressDoesNotPreventNotifyingNewAddress(): void
    {
        $user = new User();
        $user->setUserIdentifier('foo');
        $user->setEmail('new@example.com');
        $user->setEnabled(true);

        $uow = $this->createMock(UnitOfWork::class);
        $uow->method('getScheduledEntityUpdates')->willReturn([$user]);
        $uow->method('getEntityChangeSet')->willReturn(['email' => ['old@example.com', 'new@example.com']]);
        $uow->method('getScheduledEntityInsertions')->willReturn([]);
        $uow->method('getScheduledEntityDeletions')->willReturn([]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getUnitOfWork')->willReturn($uow);

        $recipients = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->exactly(2))->method('dispatch')->willReturnCallback(function (object $event) use (&$recipients): EmailEvent {
            self::assertInstanceOf(EmailEvent::class, $event);
            $recipient = $event->getEmail()->getTo()[0]->getAddress();
            $recipients[] = $recipient;
            if ($recipient === 'old@example.com') {
                throw new \RuntimeException('Recipient address rejected');
            }

            return $event;
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Failed sending security notification: Recipient address rejected');

        $sut = new SecurityNotificationSubscriber(
            new SecurityNotificationMailer($dispatcher, $this->createStub(TranslatorInterface::class), $this->createStub(UrlGeneratorInterface::class), new RequestStack(), []),
            $logger
        );
        $sut->onFlush(new OnFlushEventArgs($em));
        $sut->postFlush(new PostFlushEventArgs($em));

        self::assertEquals(['old@example.com', 'new@example.com'], $recipients);
    }
}
