<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\User;

use App\Entity\User;
use App\User\ExternalUserSanitizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\EmailValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;

#[CoversClass(ExternalUserSanitizer::class)]
class ExternalUserSanitizerTest extends TestCase
{
    private function createSut(LoggerInterface $logger): ExternalUserSanitizer
    {
        $validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            // the application uses framework.validation.email_validation_mode: html5
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([EmailValidator::class => new EmailValidator(Email::VALIDATION_MODE_HTML5)]))
            ->getValidator();

        return new ExternalUserSanitizer($validator, $logger);
    }

    public function testEmptyAvatarIsNotTouched(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $user = new User();
        $user->setUserIdentifier('foobar');

        $this->createSut($logger)->sanitize($user);

        self::assertNull($user->getAvatar());
    }

    public function testAbsoluteUrlIsNotTouched(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $user = new User();
        $user->setUserIdentifier('foobar');
        $user->setAvatar('https://www.example.com/avatar.png');

        $this->createSut($logger)->sanitize($user);

        self::assertEquals('https://www.example.com/avatar.png', $user->getAvatar());
    }

    public function testRelativeUrlIsRemovedAndLogged(): void
    {
        $message = '';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->willReturnCallback(function (string $logMessage) use (&$message): void {
            $message = $logMessage;
        });

        $user = new User();
        $user->setUserIdentifier('foobar');
        $user->setAvatar('/images/avatar.png');

        $this->createSut($logger)->sanitize($user);

        self::assertNull($user->getAvatar());
        self::assertStringContainsString('/images/avatar.png', $message);
        self::assertStringContainsString('"avatar"', $message);
        self::assertStringContainsString('"foobar"', $message);
    }

    public function testTooLongUrlIsRemovedAndShortenedInLog(): void
    {
        $message = '';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->willReturnCallback(function (string $logMessage) use (&$message): void {
            $message = $logMessage;
        });

        $avatar = 'https://www.example.com/' . str_repeat('a', 250) . '.png';
        $user = new User();
        $user->setUserIdentifier('foobar');
        $user->setAvatar($avatar);

        $this->createSut($logger)->sanitize($user);

        self::assertNull($user->getAvatar());
        self::assertStringContainsString(substr($avatar, 0, 100) . '...', $message);
        self::assertStringNotContainsString($avatar, $message);
    }

    public function testValidEmailIsNotTouched(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $user = new User();
        $user->setUserIdentifier('foobar');
        $user->setEmail('new@example.com');

        $this->createSut($logger)->sanitizeEmail($user, 'old@example.com');

        self::assertEquals('new@example.com', $user->getEmail());
    }

    public function testUnchangedEmailIsNotValidated(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        // e.g. an existing account with an email, which was stored before validation existed
        $user = new User();
        $user->setUserIdentifier('foobar');
        $user->setEmail('foobar');

        $this->createSut($logger)->sanitizeEmail($user, 'foobar');

        self::assertEquals('foobar', $user->getEmail());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function getInvalidEmails(): iterable
    {
        yield 'accent' => ['admín@example.com'];
        yield 'combining mark' => ["admi\u{0301}n@example.com"];
        yield 'fullwidth character' => ["\u{FF41}dmin@example.com"];
        yield 'no email' => ['foobar'];
        yield 'empty' => [''];
    }

    #[DataProvider('getInvalidEmails')]
    public function testInvalidEmailIsReplacedAndLogged(string $email): void
    {
        $message = '';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->willReturnCallback(function (string $logMessage) use (&$message): void {
            $message = $logMessage;
        });

        $user = new User();
        $user->setUserIdentifier('foobar');
        $user->setEmail($email);

        $this->createSut($logger)->sanitizeEmail($user, 'old@example.com');

        self::assertEquals('old@example.com', $user->getEmail());
        self::assertStringContainsString('"email"', $message);
        self::assertStringContainsString('"foobar"', $message);
    }
}
