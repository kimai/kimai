<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Command;

use App\Configuration\LocaleService;
use App\Constants;
use App\Entity\AccessToken;
use App\Entity\User;
use App\Event\EmailEvent;
use App\Mail\SecurityNotificationMailer;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Mime\Email;

#[AsCommand(name: 'kimai:mail:test', description: 'Send a test email using MAILER_URL and MAILER_FROM')]
final class MailTestCommand extends Command
{
    /**
     * Templates which can be sent with the "--template" option.
     * When adding a new one, it also has to be added in sendTemplate().
     * @internal
     */
    public const TEMPLATES = [
        'email_changed',
        'username_changed',
        'password_changed',
        'totp_enabled',
        'totp_disabled',
        'access_token_created',
        'access_token_deleted',
        'password_forgotten',
    ];

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly SecurityNotificationMailer $securityMailer,
        private readonly LocaleService $localeService,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('to', InputArgument::REQUIRED, 'The email address to send the email to');
        $this->addOption(
            'template',
            null,
            InputOption::VALUE_REQUIRED,
            'Send a specific email template with test data, one of: ' . implode(', ', self::TEMPLATES),
            null,
            self::TEMPLATES
        );
        $this->addOption(
            'language',
            null,
            InputOption::VALUE_REQUIRED,
            'The language of the email template, e.g. "de" (default: "' . User::DEFAULT_LANGUAGE . '")',
            null,
            fn (): array => $this->localeService->getTranslatedLocales()
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $to = $input->getArgument('to');
        if (!\is_string($to) || $to === '') {
            throw new \InvalidArgumentException('Need a non-empty "to" address');
        }

        $template = $input->getOption('template');
        $language = $input->getOption('language');

        if ($template === null) {
            if ($language !== null) {
                $io->error('The "--language" option can only be used together with "--template"');

                return Command::FAILURE;
            }

            $this->sendTestEmail($to);

            return Command::SUCCESS;
        }

        if (!\is_string($template) || !\in_array($template, self::TEMPLATES, true)) {
            $io->error(\sprintf('Unknown template "%s", allowed are: %s', \is_string($template) ? $template : '', implode(', ', self::TEMPLATES)));

            return Command::FAILURE;
        }

        $language ??= User::DEFAULT_LANGUAGE;
        $languages = $this->localeService->getTranslatedLocales();
        if (!\is_string($language) || !\in_array($language, $languages, true)) {
            $io->error(\sprintf('Unknown language "%s", allowed are: %s', \is_string($language) ? $language : '', implode(', ', $languages)));

            return Command::FAILURE;
        }

        $this->sendTemplate($template, $to, $language);
        $io->success(\sprintf('Sent template "%s" in language "%s" to %s', $template, $language, $to));

        return Command::SUCCESS;
    }

    private function sendTestEmail(string $to): void
    {
        $message = new Email();
        $message->to($to);
        $message->subject('Test email - ' . Constants::SOFTWARE);
        $message->text('This is a test email from your time-tracker');

        $this->dispatcher->dispatch(new EmailEvent($message));
    }

    /**
     * Only uses test data, which is never persisted.
     */
    private function sendTemplate(string $template, string $to, string $language): void
    {
        $user = $this->createTestUser($to, $language);

        match ($template) {
            // the given address is the new one, the previous address is fake and does not receive an email
            'email_changed' => $this->securityMailer->sendEmailChanged($user, 'previous@example.com', $to),
            'username_changed' => $this->securityMailer->sendUsernameChanged($user, 'previous_user'),
            'password_changed' => $this->securityMailer->sendPasswordChanged($user),
            'totp_enabled' => $this->securityMailer->sendTotpEnabled($user),
            'totp_disabled' => $this->securityMailer->sendTotpDisabled($user),
            'access_token_created' => $this->securityMailer->sendAccessTokenCreated($this->createTestAccessToken($user)),
            'access_token_deleted' => $this->securityMailer->sendAccessTokenDeleted($this->createTestAccessToken($user)),
            'password_forgotten' => $this->securityMailer->sendPasswordReset($user, 'https://www.example.com/auth/link/check?user=test_user&expires=0&hash=test'),
            default => throw new \InvalidArgumentException(\sprintf('Unknown template "%s"', $template)),
        };
    }

    private function createTestUser(string $email, string $language): User
    {
        $user = new User();
        $user->setLanguage($language);
        $user->setUserIdentifier('test_user');
        $user->setAlias('Test User');
        $user->setEmail($email);
        $user->setEnabled(true);

        return $user;
    }

    private function createTestAccessToken(User $user): AccessToken
    {
        $accessToken = new AccessToken($user, 'test-token-never-persisted');
        $accessToken->setName('Test API token');

        return $accessToken;
    }
}
