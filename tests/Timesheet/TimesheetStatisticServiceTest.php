<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Timesheet;

use App\Entity\User;
use App\Event\TimesheetStatisticsQueryEvent;
use App\Model\DailyStatistic;
use App\Model\MonthlyStatistic;
use App\Repository\Query\TimesheetStatisticQuery;
use App\Tests\KernelTestTrait;
use App\Tests\TeamRestrictedTimesheetTrait;
use App\Timesheet\TimesheetStatisticService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[CoversClass(TimesheetStatisticService::class)]
#[Group('integration')]
class TimesheetStatisticServiceTest extends KernelTestCase
{
    use KernelTestTrait;
    use TeamRestrictedTimesheetTrait;

    private function getSut(): TimesheetStatisticService
    {
        $service = self::getContainer()->get(TimesheetStatisticService::class);
        self::assertInstanceOf(TimesheetStatisticService::class, $service);

        return $service;
    }

    /**
     * @param array<User> $users
     */
    private function createQuery(array $users, ?User $currentUser): TimesheetStatisticQuery
    {
        $query = new TimesheetStatisticQuery(new \DateTime('2020-05-01 00:00:00'), new \DateTime('2020-05-31 23:59:59'), $users);
        $query->setCurrentUser($currentUser);

        return $query;
    }

    /**
     * @param array<DailyStatistic|MonthlyStatistic> $stats
     * @return array<int, int>
     */
    private function getDurationByUser(array $stats): array
    {
        $durations = [];
        foreach ($stats as $stat) {
            $id = $stat->getUser()->getId();
            self::assertIsInt($id);
            $durations[$id] = 0;
            foreach ($stat->getData() as $date) {
                $durations[$id] += $date->getTotalDuration();
            }
        }

        return $durations;
    }

    /**
     * @param array<int|string, array<int, array{project: string, activities: array<int, array{activity: string, data: DailyStatistic|MonthlyStatistic}>}>> $stats
     * @return array<int, int>
     */
    private function countActivitiesByUser(array $stats): array
    {
        $amount = [];
        foreach ($stats as $userId => $projects) {
            $amount[(int) $userId] = 0;
            foreach ($projects as $project) {
                $amount[(int) $userId] += \count($project['activities']);
            }
        }

        return $amount;
    }

    public function testStatisticsWithoutCurrentUserAreNotLimited(): void
    {
        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();
        $query = $this->createQuery([$teamlead, $member], null);

        $teamleadId = $teamlead->getId();
        self::assertNotNull($teamleadId);
        $memberId = $member->getId();
        self::assertNotNull($memberId);

        $expected = [$teamleadId => 3600, $memberId => 10800];

        $sut = $this->getSut();

        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 3], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 3], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));
    }

    /**
     * A teamlead sees all of his own records, but from his team members only the ones
     * for customers, projects and activities which he can access himself.
     */
    public function testStatisticsForTeamleadAreLimited(): void
    {
        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();
        $query = $this->createQuery([$teamlead, $member], $teamlead);

        $teamleadId = $teamlead->getId();
        self::assertNotNull($teamleadId);
        $memberId = $member->getId();
        self::assertNotNull($memberId);

        $expected = [$teamleadId => 3600, $memberId => 3600];

        $sut = $this->getSut();

        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 1], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 1], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));
    }

    /**
     * Plugins can extend the query with their own joins and parameters. The names used here
     * are the common ones and must not collide with the ones from the permission criteria.
     */
    public function testListenerCanJoinWithCommonAliases(): void
    {
        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();
        $query = $this->createQuery([$teamlead, $member], $teamlead);

        $teamleadId = $teamlead->getId();
        self::assertNotNull($teamleadId);
        $memberId = $member->getId();
        self::assertNotNull($memberId);

        $expected = [$teamleadId => 3600, $memberId => 3600];

        $calls = 0;
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(TimesheetStatisticsQueryEvent::class, function (TimesheetStatisticsQueryEvent $event) use (&$calls): void {
            $calls++;
            $qb = $event->getQueryBuilder();
            $qb
                ->leftJoin('t.project', 'p')
                ->leftJoin('p.customer', 'c')
                ->leftJoin('t.activity', 'a')
                ->andWhere($qb->expr()->notIn('p.id', ':teams'))
                ->setParameter('teams', [0])
            ;
        });

        $sut = $this->getSut();

        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 1], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 1], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));
        self::assertSame(4, $calls);
    }

    public function testStatisticsForOwnRecordsAreNotLimited(): void
    {
        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();
        $query = $this->createQuery([$member], $member);

        $teamleadId = $teamlead->getId();
        self::assertNotNull($teamleadId);
        $memberId = $member->getId();
        self::assertNotNull($memberId);

        $expected = [$memberId => 10800];

        $sut = $this->getSut();

        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$memberId => 3], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$memberId => 3], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));
    }

    public function testStatisticsForUserWhoCanSeeAllDataAreNotLimited(): void
    {
        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();
        $admin = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $admin->initCanSeeAllData(true);
        $query = $this->createQuery([$teamlead, $member], $admin);

        $teamleadId = $teamlead->getId();
        self::assertNotNull($teamleadId);
        $memberId = $member->getId();
        self::assertNotNull($memberId);

        $expected = [$teamleadId => 3600, $memberId => 10800];

        $sut = $this->getSut();

        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 3], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 3], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));
    }

    /**
     * Only the customer is limited to a team, projects and activities have no team.
     */
    public function testStatisticsAreLimitedByCustomerTeam(): void
    {
        [$teamlead, $member] = $this->createCustomerRestrictedTimesheets();
        $admin = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $sut = $this->getSut();

        $teamleadId = $teamlead->getId();
        self::assertNotNull($teamleadId);
        $memberId = $member->getId();
        self::assertNotNull($memberId);

        // the teamlead sees his own record, but not the one of his team member
        $query = $this->createQuery([$teamlead, $member], $teamlead);
        $expected = [$teamleadId => 3600, $memberId => 3600];
        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 1], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 1], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));

        // own records are not limited
        $query = $this->createQuery([$member], $member);
        $expected = [$memberId => 7200];
        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$memberId => 2], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$memberId => 2], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));

        // users with the permission to see all data are not limited
        $query = $this->createQuery([$teamlead, $member], $admin);
        $expected = [$teamleadId => 3600, $memberId => 7200];
        self::assertEquals($expected, $this->getDurationByUser($sut->getDailyStatistics($query)));
        self::assertEquals($expected, $this->getDurationByUser($sut->getMonthlyStats($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 2], $this->countActivitiesByUser($sut->getDailyStatisticsGrouped($query)));
        self::assertEquals([$teamleadId => 1, $memberId => 2], $this->countActivitiesByUser($sut->getMonthlyStatisticsGrouped($query)));
    }
}
