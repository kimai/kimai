<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Timesheet\Calculator;

use App\Entity\Activity;
use App\Entity\ActivityRate;
use App\Entity\Customer;
use App\Entity\CustomerRate;
use App\Entity\Project;
use App\Entity\ProjectRate;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Tests\Mocks\RateServiceFactory;
use App\Timesheet\Calculator\RateCalculator;
use App\Timesheet\RateService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RateCalculator::class)]
class RateCalculatorTest extends TestCase
{
    private function getRateService(array $rules = [], array $rates = []): RateService
    {
        $factory = new RateServiceFactory($this);

        return $factory->create($rules, $rates);
    }

    private function assertRateByTimesheetHourlyRate(int $duration, float $hourlyRate, float $rate): void
    {
        $record = new Timesheet();
        $record->setEnd(new \DateTime());
        $record->setDuration($duration);
        $record->setHourlyRate($hourlyRate);
        $record->setActivity(new Activity());
        $record->setUser($this->getTestUser());

        $sut = new RateCalculator($this->getRateService());
        $sut->calculate($record, []);
        self::assertEquals($rate, $record->getRate());
    }

    public function testCalculateWithTimesheetHourlyRate(): void
    {
        $this->assertRateByTimesheetHourlyRate(1800, 100, 50);
        $this->assertRateByTimesheetHourlyRate(400, 100, 11.1111);
        $this->assertRateByTimesheetHourlyRate(1234, 100, 34.2778);
        $this->assertRateByTimesheetHourlyRate(2739, 100, 76.0833);
    }

    public function testCalculateWithTimesheetFixedRate(): void
    {
        $record = new Timesheet();
        $record->setEnd(new \DateTime());
        $record->setDuration(1800);
        $record->setFixedRate(10);
        // make sure that fixed rate is always applied, even if hourly rate is set
        $record->setHourlyRate(99);
        $record->setActivity(new Activity());
        $record->setUser($this->getTestUser());

        $sut = new RateCalculator($this->getRateService());
        $sut->calculate($record, []);
        self::assertEquals(10, $record->getRate());
    }

    public static function getRateTestData()
    {   //             expected, expInt, durat, userH,  userIn, timeH,  timeF,  actH,   actIn,  actF,    proH,   proIn,  proFi,   custH,  custIn, custF
        yield 'a0' => [0.0,     0.0,    0,      0,      0,      null,   null,   null,   null,   false,   null,   null,   false,   null,   null,   false];
        yield 'a2' => [0.0,     0.0,    0,      0,      null,   null,   null,   null,   null,   false,   null,   null,   false,   null,   null,   false];
        yield 'a4' => [0.0,     0.0,    1800,   0,      0,      null,   null,   null,   null,   false,   null,   null,   false,   null,   null,   false];
        yield 'a6' => [0.5,     6.72,   1800,   1,      13.44,  null,   null,   null,   null,   false,   null,   null,   false,   null,   null,   false];
        yield 'a8' => [0.0,     1,      0,      0,      0,      0,      0,      0,      1,      true,    0,      null,   true,    0,      null,   true];
        // rate: 1.5 => timesheet hourly rate , internal: 2.5 => activity hourly rate (30 min)
        yield 'b1' => [1.5,     0.5,    1800,   1,      1,      3,      null,   5,      null,   false,   7,      null,   false,   9,      null,   false];
        yield 'b2' => [2.5,     4.5,    1800,   1,      9,      null,   null,   5,      null,   false,   7,      null,   false,   9,      null,   false];
        yield 'b3' => [3.5,     6.5,    1800,   1,      1,      null,   null,   null,   null,   false,   7,      13,     false,   9,      9,      false];
        yield 'b4' => [4.5,     6.5,    1800,   1,      15,     null,   null,   null,   null,   false,   null,   null,   false,   9,      13,     false];
        // rate: 2.0 => timesheet fixed rate , internal: users internal hourly rate * duration (30 min)
        yield 'b5' => [2.0,     0.5,    1800,   1,      1,      null,   2,      3,      null,   true,    4,      null,   true,    5,      null,   true];
        yield 'b6' => [3.0,     1.5,    1800,   1,      3,      null,   null,   3,      null,   true,    4,      null,   true,    5,      null,   true];
        yield 'b7' => [4.0,     3.5,    1800,   1,      7,      null,   null,   null,   null,   false,   4,      null,   true,    5,      null,   true];
        yield 'b8' => [3.0,     2.35,   1800,   1,      4.7,    null,   null,   3,      null,   true,    null,   null,   false,   5,      null,   true];
        // rate: 2.0 => timesheet fixed rate , internal: 35.5 => users internal hourly rate 71 (30 min)
        yield 'b9' => [2.0,     35.5,   1800,   1,      71,     null,   2,      null,   null,   false,   null,   null,   false,   5,      null,   true];
        // rate: 5.0 => timesheet hourly rate , internal: 7.5 => user internal rate (30 min)
        yield 'c0' => [5.0,     7.5,    1800,   100,    15,     10,     null,   null,   null,   false,   null,   null,   false,   null,   null,   false];
        // internal: 50 because no rule applies and the users internal hourly rate is used (30 min)
        yield 'd0' => [10,      50,     1800,   100,    100,    null,   10,     null,   null,   false,   null,   null,   false,   null,   null,   false];
        yield 'e0' => [10,      50,     1800,   100,    100,    null,   null,   20,     null,   false,   null,   null,   false,   null,   null,   false];
        yield 'f0' => [20,      78,     1800,   100,    100,    null,   null,   20,     78,     true,    null,   null,   false,   null,   null,   false];
        yield 'g0' => [15,      11.5,   1800,   100,    100,    null,   null,   null,   null,   false,   30,     23,     false,   null,   null,   false];
        yield 'h0' => [30,      50,     1800,   100,    100,    null,   null,   null,   null,   false,   30,     null,   true,    null,   null,   false];
        yield 'i0' => [20,      13.5,   1800,   100,    100,    null,   null,   null,   null,   false,   null,   null,   false,   40,     27,     false];
        yield 'j0' => [40,      84,     1800,   100,    45,     null,   null,   null,   null,   false,   null,   null,   false,   40,     84,     true];
        // make sure the last fallback for the internal rate is the users hourly rate
        yield 'k0' => [8.82,    6,      1800,   17.64,  12,     null,   null,   null,   null,   false,   null,   null,   false,   null,   null,   true];
        yield 'k1' => [8.82,    8.82,   1800,   17.64,  null,   null,   null,   null,   null,   false,   null,   null,   false,   null,   null,   true];
        // fixed rate with a user internal (hourly) rate: the internal rate is calculated from the duration - see #4801
        yield 'l0' => [50.0,    0.0,    0,      0,      100,    null,   50,     null,   null,   false,   null,   null,   false,   null,   null,   false];
        yield 'l1' => [50.0,    25.0,   900,    0,      100,    null,   50,     null,   null,   false,   null,   null,   false,   null,   null,   false];
        // fixed rate without a user internal rate: the fixed rate is used as fallback for the internal rate
        yield 'l2' => [50.0,    50.0,   900,    0,      null,   null,   50,     null,   null,   false,   null,   null,   false,   null,   null,   false];
    }

    #[DataProvider('getRateTestData')]
    public function testRates(
        float $expectedRate,
        float $expectedInternalRate,
        int $duration,
        float $userRate,
        ?float $userInternalRate,
        ?float $timesheetHourly,
        ?float $timesheetFixed,
        ?float $activityRate,
        ?float $activityInternal,
        bool $activityIsFixed,
        ?float $projectRate,
        ?float $projectInternal,
        bool $projectIsFixed,
        ?float $customerRate,
        ?float $customerInternal,
        bool $customerIsFixed
    ) {
        $customer = new Customer('foo');

        $project = new Project();
        $project->setCustomer($customer);

        $activity = new Activity();
        $activity->setProject($project);

        $timesheet = new Timesheet();
        $timesheet->setEnd(new \DateTime());
        $timesheet->setHourlyRate($timesheetHourly);
        $timesheet->setFixedRate($timesheetFixed);
        $timesheet->setActivity($activity);
        $timesheet->setProject($project);
        $timesheet->setDuration($duration);
        $timesheet->setUser($this->getTestUser($userRate, $userInternalRate));

        $rates = [];

        if (null !== $customerRate) {
            $rate = new CustomerRate();
            $rate->setRate($customerRate);
            $rate->setIsFixed($customerIsFixed);
            if (null !== $customerInternal) {
                $rate->setInternalRate($customerInternal);
            }
            $rates[] = $rate;
        }

        if (null !== $projectRate) {
            $rate = new ProjectRate();
            $rate->setRate($projectRate);
            $rate->setIsFixed($projectIsFixed);
            if (null !== $projectInternal) {
                $rate->setInternalRate($projectInternal);
            }
            $rates[] = $rate;
        }

        if (null !== $activityRate) {
            $rate = new ActivityRate();
            $rate->setRate($activityRate);
            $rate->setIsFixed($activityIsFixed);
            if (null !== $activityInternal) {
                $rate->setInternalRate($activityInternal);
            }
            $rates[] = $rate;
        }

        $sut = new RateCalculator($this->getRateService([], $rates));
        $sut->calculate($timesheet, []);
        self::assertEquals($expectedRate, $timesheet->getRate());
        self::assertEquals($expectedInternalRate, $timesheet->getInternalRate());
    }

    protected function getTestUser(?float $rate = 75.0, ?float $internalRate = 75.0): User
    {
        $user = new User();

        $pref = new UserPreference(UserPreference::HOURLY_RATE, $rate);
        $prefInt = new UserPreference(UserPreference::INTERNAL_RATE, $internalRate);

        $user->setPreferences([$pref, $prefInt]);

        return $user;
    }

    /**
     * @return iterable<string, array{0: array<string, array<mixed>>, 1: float|null, 2: float}>
     */
    public static function getInternalRateChangesets(): iterable
    {
        yield 'description' => [['description' => ['foo', 'bar']], 1000.0, 1000.0];
        yield 'billable' => [['billable' => [true, false]], 1000.0, 1000.0];
        yield 'same begin' => [['begin' => [new \DateTime('2026-01-01 10:00:00'), new \DateTime('2026-01-01 10:00:00')]], 1000.0, 1000.0];
        yield 'begin' => [['begin' => [new \DateTime('2026-01-01 10:00:00'), new \DateTime('2026-01-01 11:00:00')]], 1000.0, 1100.0];
        yield 'end of running record' => [['end' => [null, new \DateTime('2026-01-01 11:00:00')]], 0.0, 1100.0];
        yield 'duration' => [['duration' => [3600, 7200]], 1000.0, 1100.0];
        yield 'hourly rate' => [['hourlyRate' => [900, 1000]], 1000.0, 1100.0];
        yield 'reset by project change' => [['project' => [null, null]], null, 1100.0];
        yield 'rates were reset' => [['description' => ['foo', 'bar']], null, 1100.0];
        yield 'new record' => [[], 1000.0, 1100.0];
    }

    /**
     * @param array<string, array<mixed>> $changeset
     */
    #[DataProvider('getInternalRateChangesets')]
    public function testInternalRateIsOnlyRecalculatedForRelevantChanges(array $changeset, ?float $internalRate, float $expected): void
    {
        $record = new Timesheet();
        $record->setBegin(new \DateTime('-2 hours'));
        $record->setEnd(new \DateTime());
        $record->setDuration(7200);
        $record->setHourlyRate(1000);
        $record->setInternalRate($internalRate);
        $record->setActivity(new Activity());
        $record->setUser($this->getTestUser(1100, 550));

        $sut = new RateCalculator($this->getRateService());
        $sut->calculate($record, $changeset);

        self::assertEquals(2000, $record->getRate());
        self::assertEquals($expected, $record->getInternalRate());
    }

    public function testCalculateWithEmptyEnd(): void
    {
        $record = new Timesheet();
        $record->setBegin(new \DateTime());
        $record->setDuration(1800);
        $record->setFixedRate(100);
        $record->setHourlyRate(100);
        $record->setActivity(new Activity());

        self::assertEquals(0, $record->getRate());

        $sut = new RateCalculator($this->getRateService());
        $sut->calculate($record, []);
        self::assertEquals(0, $record->getRate());
    }

    /**
     * Uses the hourly rate from user_preferences to calculate the rate.
     */
    #[DataProvider('getRuleDefinitions')]
    public function testCalculateWithRulesByUsersHourlyRate(int $duration, array $rules, float $expectedRate): void
    {
        $end = new \DateTime('12:00:00', new \DateTimeZone('UTC'));
        $start = clone $end;
        $start->setTimestamp($end->getTimestamp() - $duration);

        $record = new Timesheet();
        $record->setUser($this->getTestUser());
        $record->setBegin($start);
        $record->setDuration($duration);
        $record->setActivity(new Activity());

        self::assertEquals(0, $record->getRate());

        $record->setEnd($end);

        $sut = new RateCalculator($this->getRateService($rules));
        $sut->calculate($record, []);

        self::assertEquals($expectedRate, $record->getRate());
    }

    public static function getRuleDefinitions(): array
    {
        $start = new \DateTime('12:00:00', new \DateTimeZone('UTC'));
        $day = $start->format('l');

        return [
            [
                31837, // 31824 = 8,84
                [],
                663.2708
            ],
            [
                31837, // 31824 = 8,84
                [
                    'default' => [
                        'days' => [$day],
                        'factor' => 2.0
                    ],
                    'foo' => [
                        'days' => ['bar'],
                        'factor' => 1.5
                    ],
                ],
                1326.5417
            ],
            [
                31837, // 31824 = 8,84
                [
                    'default' => [
                        'days' => [$day],
                        'factor' => 2.0
                    ],
                    'foo' => [
                        'days' => ['MonDay', 'tUEsdAy', 'WEdnesday', 'THursday', 'friDay', 'SATURday', 'sunDAY'],
                        'factor' => 1.5
                    ],
                ],
                2321.4479
            ],
        ];
    }
}
