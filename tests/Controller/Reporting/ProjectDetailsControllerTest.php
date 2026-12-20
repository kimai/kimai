<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Reporting;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use App\Tests\DataFixtures\ActivityFixtures;
use App\Tests\DataFixtures\CustomerFixtures;
use App\Tests\DataFixtures\ProjectFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\Tests\TeamRestrictedTimesheetTrait;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class ProjectDetailsControllerTest extends AbstractControllerBaseTestCase
{
    use TeamRestrictedTimesheetTrait;

    public function testReportIsSecure(): void
    {
        $this->assertUrlIsSecured('/reporting/project_details');
    }

    public function testReport(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $customers = new CustomerFixtures();
        $customers->setIsVisible(true);
        $customers->setAmount(1);
        $customers = $this->importFixture($customers);

        $projects = new ProjectFixtures();
        $projects->setCustomers($customers);
        $projects->setAmount(1);
        $projects->setIsVisible(true);
        $projects = $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setAmount(1);
        $activities->setIsGlobal(true);
        $activities = $this->importFixture($activities);

        $timesheets = new TimesheetFixtures();
        $timesheets->setAmount(50);
        $timesheets->setActivities($activities);
        $this->importFixture($timesheets);

        $this->assertAccessIsGranted($client, '/reporting/project_details');
        $this->assertHasNoEntriesWithFilter($client);

        $this->assertAccessIsGranted($client, '/reporting/project_details?project=' . $projects[0]->getId());
        $rows = $client->getCrawler()->filterXPath("//form[@id='report-form']");
        self::assertEquals(1, $rows->count());

        $rows = $client->getCrawler()->filterXPath("//div[@id='reporting-content']//ul[contains(@class, 'nav-pills')]");
        self::assertGreaterThan(1, $rows->count());
    }

    /**
     * The submitted project ID was OR-ed with the team permission criteria of the project select,
     * which rendered the name of a team-restricted project (and its customer) as selected option.
     */
    public function testReportDoesNotDiscloseForeignTeamProject(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $ownTeam = new Team('project details own team');
        $ownTeam->addTeamlead($this->getUserByRole(User::ROLE_TEAMLEAD));
        $em->persist($ownTeam);

        $foreignTeam = new Team('project details foreign team');
        $em->persist($foreignTeam);

        $customer = new Customer('GHSA details secret customer');
        $customer->setCountry('DE');
        $customer->setCurrency('EUR');
        $customer->setTimezone('Europe/Berlin');
        $foreignTeam->addCustomer($customer);
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA details secret project');
        $project->setCustomer($customer);
        $foreignTeam->addProject($project);
        $em->persist($project);

        $em->flush();

        $this->assertAccessIsGranted($client, '/reporting/project_details?project=' . $project->getId());
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);

        self::assertStringNotContainsString('GHSA details secret customer', $content, 'Name of a foreign team customer was disclosed');
        self::assertStringNotContainsString('GHSA details secret project', $content, 'Name of a foreign team project was disclosed');
    }

    /**
     * The project belongs to the own team, but one of its activities is limited to a foreign team:
     * the teamlead must not see the records of his team members for that activity.
     */
    public function testReportHidesRecordsOfForeignTeamActivity(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $projectId = $this->createProjectWithForeignTeamActivity();

        $this->assertAccessIsGranted($client, '/reporting/project_details?project=' . $projectId);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString('Visible activity', $content);
        self::assertStringNotContainsString('Restricted activity', $content);
    }

    /**
     * Control for testReportHidesRecordsOfForeignTeamActivity(): users with the
     * permission to see all data are not limited.
     */
    public function testReportShowsRecordsOfForeignTeamActivityToAdmin(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $projectId = $this->createProjectWithForeignTeamActivity();

        $this->assertAccessIsGranted($client, '/reporting/project_details?project=' . $projectId);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString('Visible activity', $content);
        self::assertStringContainsString('Restricted activity', $content);
    }

    private function createProjectWithForeignTeamActivity(): int
    {
        [$ownTeam, $foreignTeam] = $this->createOwnAndForeignTeam();
        $member = $this->getUserByRole(User::ROLE_USER);
        $timesheet = $this->createTeamTimesheet($member, 'Shared project', 'Visible activity', [$ownTeam]);
        $project = $timesheet->getProject();
        self::assertNotNull($project);

        $em = $this->getEntityManager();

        $activity = new Activity();
        $activity->setName('Restricted activity');
        $activity->setProject($project);
        $foreignTeam->addActivity($activity);
        $em->persist($activity);

        $restricted = new Timesheet();
        $restricted->setUser($member);
        $restricted->setProject($project);
        $restricted->setActivity($activity);
        $restricted->setBegin(new \DateTime('2020-05-13 12:00:00'));
        $restricted->setEnd(new \DateTime('2020-05-13 14:00:00'));
        $restricted->setDuration(7200);
        $em->persist($restricted);
        $em->flush();

        $id = $project->getId();
        self::assertIsInt($id);

        return $id;
    }
}
