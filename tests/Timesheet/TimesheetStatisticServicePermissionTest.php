<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Timesheet;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Repository\Query\TimesheetStatisticQuery;
use App\Tests\Repository\AbstractRepositoryTestCase;
use App\Timesheet\TimesheetStatisticService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The report aggregates must not leak timesheets a team lead cannot access,
 * see GHSA reports in #6155 / #6339.
 */
#[CoversClass(TimesheetStatisticService::class)]
#[Group('integration')]
class TimesheetStatisticServicePermissionTest extends AbstractRepositoryTestCase
{
    public function testAggregatesRespectTeamPermissions(): void
    {
        $em = $this->getEntityManager();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $member = $this->getUserByRole(User::ROLE_USER);

        $ownTeam = new Team('statistic own team');
        $ownTeam->addTeamlead($teamlead);
        $ownTeam->addUser($member);
        $em->persist($ownTeam);

        // the member is lead of a team the teamlead does not belong to
        $foreignTeam = new Team('statistic foreign team');
        $foreignTeam->addTeamlead($member);
        $em->persist($foreignTeam);

        $customer = new Customer('statistic customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $visibleProject = new Project();
        $visibleProject->setName('statistic visible project');
        $visibleProject->setCustomer($customer);
        $em->persist($visibleProject);

        $foreignProject = new Project();
        $foreignProject->setName('statistic foreign project');
        $foreignProject->setCustomer($customer);
        $foreignTeam->addProject($foreignProject);
        $em->persist($foreignProject);

        $visibleActivity = new Activity();
        $visibleActivity->setName('statistic visible activity');
        $visibleActivity->setProject($visibleProject);
        $em->persist($visibleActivity);

        $foreignActivity = new Activity();
        $foreignActivity->setName('statistic foreign activity');
        $foreignActivity->setProject($foreignProject);
        $em->persist($foreignActivity);

        $em->flush();

        $visible = new Timesheet();
        $visible->setBegin(new \DateTime('2020-01-01 10:00:00'))
            ->setEnd(new \DateTime('2020-01-01 11:00:00'))
            ->setUser($member)
            ->setProject($visibleProject)
            ->setActivity($visibleActivity);
        $em->persist($visible);

        $foreign = new Timesheet();
        $foreign->setBegin(new \DateTime('2020-01-01 12:00:00'))
            ->setEnd(new \DateTime('2020-01-01 13:00:00'))
            ->setUser($member)
            ->setProject($foreignProject)
            ->setActivity($foreignActivity);
        $em->persist($foreign);

        $em->flush();
        $em->clear();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $member = $this->getUserByRole(User::ROLE_USER);

        /** @var TimesheetStatisticService $service */
        $service = self::getContainer()->get(TimesheetStatisticService::class);

        $query = new TimesheetStatisticQuery(
            new \DateTime('2020-01-01'),
            new \DateTime('2020-01-31'),
            [$member]
        );
        $query->setCurrentUser($teamlead);

        $grouped = $service->getDailyStatisticsGrouped($query);
        $projects = array_map('strval', array_keys($grouped[$member->getId()] ?? []));

        $visibleRef = (string) $visibleProject->getId();
        $foreignRef = (string) $foreignProject->getId();

        self::assertContains($visibleRef, $projects);
        self::assertNotContains($foreignRef, $projects);

        $daily = $service->getDailyStatistics($query);
        $duration = 0;
        foreach ($daily as $stat) {
            foreach ($stat->getData() as $date) {
                $duration += $date->getTotalDuration();
            }
        }
        self::assertSame(3600, $duration);
    }
}
