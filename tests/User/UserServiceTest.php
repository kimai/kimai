<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\User;

use App\Entity\User;
use App\Entity\UserPreference;
use App\Event\UserPasswordChangedEvent;
use App\Event\UserUpdatePostEvent;
use App\Event\UserUpdatePreEvent;
use App\EventSubscriber\WorkContractPreferenceSubscriber;
use App\Repository\UserRepository;
use App\Tests\Mocks\SystemConfigurationFactory;
use App\User\UserService;
use App\WorkingTime\Calculator\WorkingTimeCalculatorDay;
use App\WorkingTime\Mode\WorkingTimeModeDay;
use App\WorkingTime\Mode\WorkingTimeModeFactory;
use App\WorkingTime\Mode\WorkingTimeModeNone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[CoversClass(UserService::class)]
class UserServiceTest extends TestCase
{
    public function testCreateNewUserAttachesWorkContractPreferencesFromSubscriber(): void
    {
        $dispatcher = new EventDispatcher();
        $voter = $this->createMock(AuthorizationCheckerInterface::class);
        $voter->expects(self::atLeastOnce())->method('isGranted')->with('contract', self::isInstanceOf(User::class))->willReturn(true);
        $dispatcher->addSubscriber(new WorkContractPreferenceSubscriber($voter, new WorkingTimeModeFactory([new WorkingTimeModeNone(), new WorkingTimeModeDay()], $this->createStub(LoggerInterface::class))));

        $sut = new UserService(
            $this->createStub(UserRepository::class),
            $dispatcher,
            $this->createStub(ValidatorInterface::class),
            SystemConfigurationFactory::createStub([
                'defaults' => [
                    'user' => [
                        'timezone' => 'Europe/Berlin',
                        'language' => 'de',
                        'locale' => 'de_AT',
                        'theme' => 'dark',
                    ],
                ],
            ]),
            $this->createStub(UserPasswordHasherInterface::class)
        );

        $user = $sut->createNewUser();

        self::assertInstanceOf(User::class, $user);
        self::assertTrue($user->isEnabled());
        self::assertTrue($user->isRegularUserOnly());
        self::assertSame([User::ROLE_USER], $user->getRoles());
        self::assertSame('Europe/Berlin', $user->getTimezone());
        self::assertSame('de', $user->getLanguage());
        self::assertSame('de_AT', $user->getLocale());
        self::assertSame('dark', $user->getSkin());

        self::assertSame(WorkingTimeModeNone::ID, $user->getWorkContractMode());
        self::assertSame(WorkingTimeModeNone::ID, $user->getPreferenceValue(UserPreference::WORK_CONTRACT_TYPE));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_MONDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_TUESDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_WEDNESDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_THURSDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_FRIDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_SATURDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_SUNDAY));
        self::assertNull($user->getPreferenceValue(UserPreference::PUBLIC_HOLIDAY_GROUP, 'foo'));
        self::assertSame('0', $user->getPreferenceValue(UserPreference::HOLIDAYS_PER_YEAR));
        self::assertNull($user->getPreferenceValue('work_start_day', 'foo'));
        self::assertNull($user->getPreferenceValue('work_last_day', 'foo'));
    }

    /**
     * @param array<object> $events
     */
    private function createUpdateSut(array &$events): UserService
    {
        $dispatcher = new EventDispatcher();
        foreach ([UserUpdatePreEvent::class, UserUpdatePostEvent::class, UserPasswordChangedEvent::class] as $eventName) {
            $dispatcher->addListener($eventName, function (object $event) use (&$events): void {
                $events[] = $event;
            });
        }

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());

        $passwordHasher = $this->createMock(UserPasswordHasherInterface::class);
        $passwordHasher->method('hashPassword')->willReturnCallback(fn (User $user, string $plain): string => 'hashed:' . $plain);

        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->once())->method('saveUser');

        return new UserService(
            $repository,
            $dispatcher,
            $validator,
            SystemConfigurationFactory::createStub([]),
            $passwordHasher
        );
    }

    public function testUpdateUserWithNewPasswordDispatchesPasswordChangedEvent(): void
    {
        $events = [];
        $sut = $this->createUpdateSut($events);

        $user = new User();
        $user->setPassword('hashed:old-password');
        $user->setPlainPassword('new-password');
        $sut->updateUser($user);

        self::assertSame('hashed:new-password', $user->getPassword());
        self::assertNull($user->getPlainPassword());
        self::assertCount(3, $events);
        self::assertInstanceOf(UserUpdatePreEvent::class, $events[0]);
        self::assertInstanceOf(UserUpdatePostEvent::class, $events[1]);
        // dispatched after the user was saved
        self::assertInstanceOf(UserPasswordChangedEvent::class, $events[2]);
        self::assertSame($user, $events[2]->getUser());
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function getEmptyPlainPasswords(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
    }

    #[DataProvider('getEmptyPlainPasswords')]
    public function testUpdateUserWithoutNewPasswordDoesNotDispatchPasswordChangedEvent(?string $plainPassword): void
    {
        $events = [];
        $sut = $this->createUpdateSut($events);

        $user = new User();
        $user->setPassword('hashed:old-password');
        $user->setPlainPassword($plainPassword);
        $sut->updateUser($user);

        self::assertSame('hashed:old-password', $user->getPassword());
        self::assertCount(2, $events);
        self::assertInstanceOf(UserUpdatePreEvent::class, $events[0]);
        self::assertInstanceOf(UserUpdatePostEvent::class, $events[1]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getExternalAuthentications(): iterable
    {
        yield 'ldap' => [User::AUTH_LDAP];
        yield 'saml' => [User::AUTH_SAML];
    }

    #[DataProvider('getExternalAuthentications')]
    public function testSwitchingToExternalAuthenticationDoesNotDispatchPasswordChangedEvent(string $auth): void
    {
        $events = [];
        $sut = $this->createUpdateSut($events);

        $user = new User();
        $user->setPassword('hashed:old-password');
        // sets a random plain password, which is hashed when saving
        $user->setAuth($auth);
        $sut->updateUser($user);

        self::assertNotSame('hashed:old-password', $user->getPassword());
        self::assertCount(2, $events);
        self::assertInstanceOf(UserUpdatePreEvent::class, $events[0]);
        self::assertInstanceOf(UserUpdatePostEvent::class, $events[1]);
    }
}
