<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\EventSubscriber;

use App\Entity\User;
use App\Entity\UserPreference;
use App\Event\UserCreateEvent;
use App\Event\UserPreferenceEvent;
use App\EventSubscriber\WorkContractPreferenceSubscriber;
use App\WorkingTime\Calculator\WorkingTimeCalculatorDay;
use App\WorkingTime\Mode\WorkingTimeModeDay;
use App\WorkingTime\Mode\WorkingTimeModeFactory;
use App\WorkingTime\Mode\WorkingTimeModeNone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[CoversClass(WorkContractPreferenceSubscriber::class)]
class WorkContractPreferenceSubscriberTest extends TestCase
{
    private function getSut(bool $isGranted = true, bool $isCalled = true): WorkContractPreferenceSubscriber
    {
        $voter = $this->createMock(AuthorizationCheckerInterface::class);
        $voter->expects($isCalled ? self::atLeastOnce() : self::never())->method('isGranted')->with('contract', self::isInstanceOf(User::class))->willReturn($isGranted);

        return new WorkContractPreferenceSubscriber($voter, new WorkingTimeModeFactory([new WorkingTimeModeNone(), new WorkingTimeModeDay()], $this->createStub(LoggerInterface::class)));
    }

    public function testPreferencesRegisterConstraints(): void
    {
        $user = new User();
        $this->getSut()->registerNewUserPreferences(new UserCreateEvent($user));

        $names = [
            UserPreference::WORK_CONTRACT_TYPE,
            WorkingTimeCalculatorDay::WORK_HOURS_MONDAY,
            WorkingTimeCalculatorDay::WORK_HOURS_TUESDAY,
            WorkingTimeCalculatorDay::WORK_HOURS_WEDNESDAY,
            WorkingTimeCalculatorDay::WORK_HOURS_THURSDAY,
            WorkingTimeCalculatorDay::WORK_HOURS_FRIDAY,
            WorkingTimeCalculatorDay::WORK_HOURS_SATURDAY,
            WorkingTimeCalculatorDay::WORK_HOURS_SUNDAY,
            UserPreference::PUBLIC_HOLIDAY_GROUP,
            UserPreference::HOLIDAYS_PER_YEAR,
            'work_start_day',
            'work_last_day',
        ];

        foreach ($names as $name) {
            $pref = $user->getPreference($name);
            self::assertNotNull($pref, $name);
            self::assertNotEmpty($pref->getConstraints(), $name);
        }
    }

    public function testGetSubscribedEvents(): void
    {
        $events = WorkContractPreferenceSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(UserPreferenceEvent::class, $events);
        self::assertSame(['registerDefaultUserPreferences', 100], $events[UserPreferenceEvent::class]);
        self::assertArrayHasKey(UserCreateEvent::class, $events);
        self::assertSame(['registerNewUserPreferences', 100], $events[UserCreateEvent::class]);
    }

    public function testOnRegisterUserPreferencesAddsMissingDefaults(): void
    {
        $user = new User();

        $sut = $this->getSut(true);
        $sut->registerNewUserPreferences(new UserCreateEvent($user));

        self::assertCount(12, $user->getPreferences());
        self::assertSame(WorkingTimeModeNone::ID, $user->getWorkContractMode());
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_MONDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_TUESDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_WEDNESDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_THURSDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_FRIDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_SATURDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_SUNDAY));
        self::assertNull($user->getPreferenceValue(UserPreference::PUBLIC_HOLIDAY_GROUP));
        self::assertSame('0', $user->getPreferenceValue(UserPreference::HOLIDAYS_PER_YEAR));
        self::assertNull($user->getPreferenceValue('work_start_day'));
        self::assertNull($user->getPreferenceValue('work_last_day'));
        self::assertSame($user, $user->getPreference(UserPreference::WORK_CONTRACT_TYPE)?->getUser());
    }

    public function testOnRegisterUserPreferencesDoesNotOverwriteExistingValues(): void
    {
        $user = new User();
        $user->setWorkContractMode('custom');
        $user->setPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_MONDAY, 28800);
        $user->setPreferenceValue('work_start_day', '2026-01-01');

        $sut = $this->getSut(false);
        $sut->registerNewUserPreferences(new UserCreateEvent($user));

        self::assertSame('custom', $user->getWorkContractMode());
        self::assertSame('28800', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_MONDAY));
        self::assertSame('2026-01-01', $user->getPreferenceValue('work_start_day'));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_TUESDAY));
        self::assertNull($user->getPreferenceValue('work_last_day'));
        self::assertCount(12, $user->getPreferences());

        // Assert enabled is set to false correctly
        self::assertExistsAndEnabled($user, WorkingTimeCalculatorDay::WORK_HOURS_MONDAY, false);
        self::assertExistsAndEnabled($user, 'work_start_day', false);
        self::assertExistsAndEnabled($user, 'work_last_day', false);
    }

    private static function assertExistsAndEnabled(User $user, string $prefName, bool $enabled): void
    {
        $pref = $user->getPreference($prefName);
        self::assertNotNull($pref);
        self::assertSame($enabled, $pref->isEnabled());
    }

    public function testRegisterDefaultUserPreferencesAddsMissingDefaultsWhenNotBooting(): void
    {
        $user = new User();

        $sut = $this->getSut(true);
        $sut->registerDefaultUserPreferences(new UserPreferenceEvent($user, [], false));

        self::assertCount(12, $user->getPreferences());
        self::assertSame(WorkingTimeModeNone::ID, $user->getWorkContractMode());
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_MONDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_TUESDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_WEDNESDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_THURSDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_FRIDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_SATURDAY));
        self::assertSame('0', $user->getPreferenceValue(WorkingTimeCalculatorDay::WORK_HOURS_SUNDAY));
        self::assertNull($user->getPreferenceValue(UserPreference::PUBLIC_HOLIDAY_GROUP));
        self::assertSame('0', $user->getPreferenceValue(UserPreference::HOLIDAYS_PER_YEAR));
        self::assertNull($user->getPreferenceValue('work_start_day'));
        self::assertNull($user->getPreferenceValue('work_last_day'));
    }

    public function testRegisterDefaultUserPreferencesDoesNothingWhileBooting(): void
    {
        $user = new User();

        $sut = $this->getSut(isCalled: false);
        $sut->registerDefaultUserPreferences(new UserPreferenceEvent($user, []));

        self::assertCount(0, $user->getPreferences());
        self::assertNull($user->getPreference(UserPreference::WORK_CONTRACT_TYPE));
        self::assertNull($user->getPreference(WorkingTimeCalculatorDay::WORK_HOURS_MONDAY));
    }
}
