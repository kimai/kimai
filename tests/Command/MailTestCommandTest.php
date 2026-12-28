<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Command;

use App\Command\MailTestCommand;
use App\Entity\AccessToken;
use App\Entity\User;
use App\Tests\KernelTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Routing\RouterInterface;

#[CoversClass(MailTestCommand::class)]
#[Group('integration')]
class MailTestCommandTest extends KernelTestCase
{
    use KernelTestTrait;

    protected Application $application;

    protected function setUp(): void
    {
        parent::setUp();
        $kernel = self::bootKernel();
        $this->application = new Application($kernel);
    }

    /**
     * @param array<string, string> $options
     */
    private function execute(array $options = []): CommandTester
    {
        $command = $this->application->find('kimai:mail:test');
        $commandTester = new CommandTester($command);
        $commandTester->execute(array_merge(['to' => 'test@example.com'], $options));

        return $commandTester;
    }

    private function assertEmail(Email $email, string $subject, string $contains): void
    {
        self::assertEquals([new Address('test@example.com')], $email->getTo());
        self::assertEquals($subject, $email->getSubject());
        self::assertStringContainsString($contains, (string) $email->getHtmlBody());
        $this->assertLogoIsEmbedded($email);
    }

    private function assertLogoIsEmbedded(Email $email): void
    {
        $inline = array_values(array_filter($email->getAttachments(), fn (DataPart $part) => $part->getDisposition() === 'inline'));
        self::assertCount(1, $inline);
        self::assertEquals('image/png', $inline[0]->getContentType());
        self::assertStringContainsString('src="cid:' . $inline[0]->getContentId() . '"', (string) $email->getHtmlBody());
    }

    public function testCommandName(): void
    {
        $command = $this->application->find('kimai:mail:test');
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }
        self::assertInstanceOf(MailTestCommand::class, $command);
    }

    public function testSendTestEmail(): void
    {
        $commandTester = $this->execute();
        $commandTester->assertCommandIsSuccessful();

        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEquals([new Address('test@example.com')], $email->getTo());
        self::assertEquals('Test email - Kimai', $email->getSubject());
        self::assertEquals('This is a test email from your time-tracker', $email->getTextBody());
    }

    public function testUnknownTemplate(): void
    {
        $commandTester = $this->execute(['--template' => 'foo']);
        self::assertEquals(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString('Unknown template "foo"', $commandTester->getDisplay());

        self::assertQueuedEmailCount(0);
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: string, 3: string}>
     */
    public static function getTemplates(): iterable
    {
        yield 'email_changed' => ['email_changed', 1, 'E-mail address changed', 'from "previous@example.com" to'];
        yield 'username_changed' => ['username_changed', 1, 'Username changed', 'from "previous_user" to "test_user"'];
        yield 'password_changed' => ['password_changed', 1, 'Password changed', 'The password of your Kimai account "Test User" was changed.'];
        yield 'totp_enabled' => ['totp_enabled', 1, 'Two-factor authentication activated', 'Two-factor authentication (2FA) was activated'];
        yield 'totp_disabled' => ['totp_disabled', 1, 'Two-factor authentication deactivated', 'Two-factor authentication (2FA) was deactivated'];
        yield 'access_token_created' => ['access_token_created', 1, 'A new API token was created', 'Test API token'];
        yield 'access_token_deleted' => ['access_token_deleted', 1, 'An API token was deleted', 'Test API token'];
        yield 'password_forgotten' => ['password_forgotten', 1, 'Sign in to Kimai', 'https://www.example.com/auth/link/check'];
    }

    #[DataProvider('getTemplates')]
    public function testSendTemplate(string $template, int $count, string $subject, string $contains): void
    {
        $commandTester = $this->execute(['--template' => $template]);
        $commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString(\sprintf('Queued template "%s" in language "en"', $template), $commandTester->getDisplay());

        self::assertQueuedEmailCount($count);
        foreach (self::getMailerMessages() as $email) {
            self::assertInstanceOf(Email::class, $email);
            $this->assertEmail($email, $subject, $contains);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function getGermanTemplates(): iterable
    {
        yield 'email_changed' => ['email_changed', 'E-Mail-Adresse geändert', 'Die E-Mail-Adresse des Kimai-Kontos'];
        yield 'username_changed' => ['username_changed', 'Benutzername geändert', 'Der Benutzername des Kimai-Kontos'];
        yield 'password_changed' => ['password_changed', 'Passwort geändert', 'Das Passwort Ihres Kimai-Kontos'];
        yield 'totp_enabled' => ['totp_enabled', 'Zwei-Faktor-Authentifizierung aktiviert', 'wurde die Zwei-Faktor-Authentifizierung (2FA) aktiviert'];
        yield 'totp_disabled' => ['totp_disabled', 'Zwei-Faktor-Authentifizierung deaktiviert', 'wurde die Zwei-Faktor-Authentifizierung (2FA) deaktiviert'];
        yield 'access_token_created' => ['access_token_created', 'Ein neuer API-Token wurde erstellt', 'Test API token'];
        yield 'access_token_deleted' => ['access_token_deleted', 'Ein API-Token wurde gelöscht', 'Test API token'];
        yield 'password_forgotten' => ['password_forgotten', 'Anmelden bei Kimai', 'Dieser Link ist nur für die nächsten 15 Minuten gültig.'];
    }

    #[DataProvider('getGermanTemplates')]
    public function testSendTemplateWithLanguage(string $template, string $subject, string $contains): void
    {
        $commandTester = $this->execute(['--template' => $template, '--language' => 'de']);
        $commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString(\sprintf('Queued template "%s" in language "de"', $template), $commandTester->getDisplay());

        self::assertNotEmpty(self::getMailerMessages());
        foreach (self::getMailerMessages() as $email) {
            self::assertInstanceOf(Email::class, $email);
            $this->assertEmail($email, $subject, $contains);
            self::assertStringContainsString('Dies ist eine automatisch generierte E-Mail', (string) $email->getHtmlBody());
            self::assertStringContainsString('Sie erhalten diese E-Mail, weil Sie ein registrierter Benutzer der Kimai Zeiterfassung sind.', (string) $email->getHtmlBody());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function getButtonTemplates(): iterable
    {
        yield 'email_changed' => ['email_changed', 'Edit profile', 'https://kimai.example.com/en/profile/test_user/edit'];
        yield 'username_changed' => ['username_changed', 'Edit profile', 'https://kimai.example.com/en/profile/test_user/edit'];
        yield 'password_changed' => ['password_changed', 'Change password', 'https://kimai.example.com/en/profile/test_user/password'];
        yield 'totp_enabled' => ['totp_enabled', 'Manage two-factor authentication', 'https://kimai.example.com/en/profile/test_user/2fa'];
        yield 'totp_disabled' => ['totp_disabled', 'Manage two-factor authentication', 'https://kimai.example.com/en/profile/test_user/2fa'];
        yield 'access_token_created' => ['access_token_created', 'Manage API tokens', 'https://kimai.example.com/en/profile/test_user/api-token'];
        yield 'access_token_deleted' => ['access_token_deleted', 'Manage API tokens', 'https://kimai.example.com/en/profile/test_user/api-token'];
    }

    #[DataProvider('getButtonTemplates')]
    public function testButtonIsOnlyShownWithDefaultUri(string $template, string $button, string $url): void
    {
        // without DEFAULT_URI the host is "localhost": the link would not work for the recipient
        $this->execute(['--template' => $template])->assertCommandIsSuccessful();
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringNotContainsString($button, (string) $email->getHtmlBody());

        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $router->getContext()->setHost('kimai.example.com');
        $router->getContext()->setScheme('https');

        $this->execute(['--template' => $template])->assertCommandIsSuccessful();
        $email = self::getMailerMessage(\count(self::getMailerMessages()) - 1);
        self::assertInstanceOf(Email::class, $email);
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString($button, $html);
        self::assertStringContainsString('href="' . $url . '"', $html);
    }

    public function testUnknownLanguage(): void
    {
        $commandTester = $this->execute(['--template' => 'email_changed', '--language' => 'xx']);
        self::assertEquals(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString('Unknown language "xx"', $commandTester->getDisplay());

        self::assertQueuedEmailCount(0);
    }

    public function testLanguageRequiresTemplate(): void
    {
        $commandTester = $this->execute(['--language' => 'de']);
        self::assertEquals(Command::FAILURE, $commandTester->getStatusCode());
        self::assertStringContainsString('The "--language" option can only be used together with', $commandTester->getDisplay());

        self::assertQueuedEmailCount(0);
    }

    public function testAllTemplatesAreTested(): void
    {
        self::assertEquals(MailTestCommand::TEMPLATES, array_keys(iterator_to_array(self::getTemplates())));
        self::assertEquals(MailTestCommand::TEMPLATES, array_keys(iterator_to_array(self::getGermanTemplates())));
    }

    public function testTemplatesDoNotPersistData(): void
    {
        $em = $this->getEntityManager();
        $users = $em->getRepository(User::class)->count([]);
        $tokens = $em->getRepository(AccessToken::class)->count([]);

        foreach (MailTestCommand::TEMPLATES as $template) {
            $this->execute(['--template' => $template])->assertCommandIsSuccessful();
        }

        self::assertEquals($users, $em->getRepository(User::class)->count([]));
        self::assertEquals($tokens, $em->getRepository(AccessToken::class)->count([]));
        self::assertEquals(0, $em->getRepository(User::class)->count(['username' => 'test_user']));
    }
}
