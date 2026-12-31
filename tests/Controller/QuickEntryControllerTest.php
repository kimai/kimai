<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller;

use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\TimesheetMeta;
use App\Entity\User;
use App\Tests\DataFixtures\ActivityFixtures;
use App\Tests\DataFixtures\CustomerFixtures;
use App\Tests\DataFixtures\ProjectFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\Tests\Mocks\QuickEntryMetaFieldSubscriberMock;
use App\Tests\TeamRestrictedTimesheetTrait;
use App\User\PermissionService;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

#[Group('integration')]
class QuickEntryControllerTest extends AbstractControllerBaseTestCase
{
    use TeamRestrictedTimesheetTrait;

    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/quick_entry/');
    }

    public function testIndexAction(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $this->request($client, '/quick_entry/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $node = $client->getCrawler()->filter('form[name=quick_entry_weekrange_form]');
        self::assertEquals(1, $node->filter('div.btn-group.week-picker-btn-group')->count());

        $node = $client->getCrawler()->filter('section.content form[name=quick_entry_form]');
        self::assertEquals(1, $node->filter('input.btn-primary[type=submit]')->count());

        $addBtn = $node->filter('button.btn-success[type=button]');
        self::assertEquals(1, $addBtn->count());
        self::assertNotNull($addBtn->attr('data-collection-prototype'));
        self::assertNotNull($addBtn->attr('data-collection-holder'));

        $rows = $client->getCrawler()->filter('section.content form[name=quick_entry_form] table.dataTable tbody tr:not(.summary)');
        self::assertEquals(3, $rows->count());
        $validate = $rows->getIterator()[0];
        $columns = [];
        foreach ($validate->childNodes as $childNode) {
            if ($childNode instanceof \DOMText) {
                continue;
            }
            if ($childNode instanceof \DOMElement && $childNode->tagName === 'td') {
                $columns[] = $childNode;
            }
        }
        // project + activity + 7 days (duration) + row totals
        self::assertCount(10, $columns);
    }

    public function testIndexActionWith(): void
    {
        $client = $this->getClientForAuthenticatedUser();

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(50);
        $fixture->setUser($this->getUserByRole());
        $fixture->setStartDate(new \DateTime('-7 days'));
        $this->importFixture($fixture);

        $this->request($client, '/quick_entry/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $node = $client->getCrawler()->filter('form[name=quick_entry_form]');
        self::assertEquals(1, $node->filter('input.btn-primary[type=submit]')->count());

        $addBtn = $node->filter('button.btn-success[type=button]');
        self::assertEquals(1, $addBtn->count());
        self::assertNotNull($addBtn->attr('data-collection-prototype'));
        self::assertNotNull($addBtn->attr('data-collection-holder'));

        $rows = $client->getCrawler()->filter('section.content form[name=quick_entry_form] table.dataTable tbody tr:not(.summary)');
        self::assertGreaterThanOrEqual(3, $rows->count());
        $validate = $rows->getIterator()[0];
        $columns = [];
        foreach ($validate->childNodes as $childNode) {
            if ($childNode instanceof \DOMText) {
                continue;
            }
            if ($childNode instanceof \DOMElement && $childNode->tagName === 'td') {
                $columns[] = $childNode;
            }
        }
        // project + activity + 7 days (duration) + row totals
        self::assertCount(10, $columns);
    }

    public function testTimesheetsAreNotMergedWhenMetaFieldValuesDiffer(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);

        $customers = new CustomerFixtures();
        $customers->setIsVisible(true);
        $customers->setAmount(1);
        $customers = $this->importFixture($customers);

        $projects = new ProjectFixtures();
        $projects->setCustomers($customers);
        $projects->setIsVisible(true);
        $projects->setAmount(1);
        $projects = $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setIsGlobal(true);
        $activities->setIsVisible(true);
        $activities->setAmount(1);
        $activities = $this->importFixture($activities);

        // two entries sharing the same project and activity, on different days of the same
        // week, but with different values for the "location" meta-field
        $begins = [new \DateTime('2020-05-12 10:00:00'), new \DateTime('2020-05-14 10:00:00')];
        $locations = ['office', 'homeoffice'];
        $counter = 0;

        $timesheets = new TimesheetFixtures();
        $timesheets->setUser($user);
        $timesheets->setProjects($projects);
        $timesheets->setActivities($activities);
        $timesheets->setAmount(2);
        $timesheets->setCallback(function (Timesheet $timesheet) use (&$counter, $begins, $locations): void {
            $begin = clone $begins[$counter];
            $end = clone $begin;
            $end->modify('+1 hour');
            $timesheet->setBegin($begin);
            $timesheet->setEnd($end);
            $timesheet->setDuration(3600);
            $timesheet->setMetaField((new TimesheetMeta())->setName('location')->setValue($locations[$counter]));
            $counter++;
        });
        $this->importFixture($timesheets);

        // register the "location" meta-field as a QuickEntry column, so it participates in the grouping
        /** @var EventDispatcher $dispatcher */
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->addSubscriber(new QuickEntryMetaFieldSubscriberMock());

        // the "date" query parameter forces the view to the week containing both entries
        $this->request($client, '/quick_entry/?date=2020-05-13');
        self::assertTrue($client->getResponse()->isSuccessful());

        $metaValues = $client->getCrawler()
            ->filter('form[name=quick_entry_form] input[name$="[metaFields][location][value]"]')
            ->each(function ($node) {
                return $node->attr('value');
            });
        $metaValues = array_values(array_filter($metaValues, static fn ($value) => $value !== null && $value !== ''));

        // before the fix both timesheets were merged into a single row and one of the meta values
        // was lost - now each distinct meta value must be represented by its own row
        self::assertContains('office', $metaValues, 'The "office" entry must be shown in its own row');
        self::assertContains('homeoffice', $metaValues, 'The "homeoffice" entry must be shown in its own row');
    }

    /**
     * Regression test for GHSA-2w7f-x78f-89q2.
     *
     * A user with "view_other_timesheet" and "edit_other_timesheet" but without
     * "create_other_timesheet" must not be able to create new records for the
     * members of the teams they lead.
     */
    public function testQuickEntryCannotCreateTimesheetForOtherUserWithoutPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $victim = $this->prepareTeamWithVictim(false);
        $victimId = $victim->getId();
        self::assertIsInt($victimId);

        $url = '/quick_entry/?user=' . $victimId . '&date=2020-05-11';
        $this->request($client, $url);
        self::assertTrue($client->getResponse()->isSuccessful());

        // a submit which sets a duration for one of the empty cells must not create a record
        $form = $client->getCrawler()->filter('form[name=quick_entry_form]')->form();
        $values = $form->getPhpValues();
        $values['quick_entry_form']['rows'][0]['timesheets'][1]['duration'] = '0:30';

        $client->request('POST', $this->createUrl($url), $values);

        self::assertCount(1, $this->findTimesheets($victim));
    }

    /**
     * Regression test for GHSA-2w7f-x78f-89q2: cells for records which cannot be
     * created are rendered disabled, so they are ignored on submit.
     */
    public function testQuickEntryDisablesNewCellsForOtherUserWithoutPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $victim = $this->prepareTeamWithVictim(false);
        $victimId = $victim->getId();
        self::assertIsInt($victimId);

        $this->request($client, '/quick_entry/?user=' . $victimId . '&date=2020-05-11');
        self::assertTrue($client->getResponse()->isSuccessful());

        $disabled = $client->getCrawler()
            ->filter('form[name=quick_entry_form] input[name$="[duration]"]')
            ->each(fn ($node) => $node->attr('disabled') !== null);

        self::assertContains(true, $disabled, 'New timesheet cells must be disabled without create_other_timesheet');
    }

    /**
     * Control for testQuickEntryCannotCreateTimesheetForOtherUserWithoutPermission():
     * with the permission granted, the very same request creates the record.
     */
    public function testQuickEntryCreatesTimesheetForOtherUserWithPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $victim = $this->prepareTeamWithVictim(true);
        $victimId = $victim->getId();
        self::assertIsInt($victimId);

        $url = '/quick_entry/?user=' . $victimId . '&date=2020-05-11';
        $this->request($client, $url);
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=quick_entry_form]')->form();
        $values = $form->getPhpValues();
        $values['quick_entry_form']['rows'][0]['timesheets'][1]['duration'] = '0:30';

        $client->request('POST', $this->createUrl($url), $values);

        self::assertCount(2, $this->findTimesheets($victim));
    }

    /**
     * A record that was running when the weekly form was rendered and was stopped
     * afterwards (another tab or device) is submitted with an empty duration and
     * was_running=1. It must not be deleted.
     */
    public function testStoppedAfterRenderIsNotDeleted(): void
    {
        $user = $this->prepareOwnTimesheet();
        $client = $this->getClientForAuthenticatedUser();

        $values = $this->submitClearedCell($client, '1');

        self::assertIsArray($values);
        $timesheets = $this->findTimesheets($user);
        self::assertCount(1, $timesheets);
        self::assertSame(3600, $timesheets[0]->getDuration(false));
        self::assertNotNull($timesheets[0]->getEnd());
    }

    /**
     * A record that is still running on submit must keep project, activity and
     * meta field changes made in the weekly form, like on main. The was_running
     * protection must not skip saving it.
     */
    public function testStillRunningRecordKeepsActivityChange(): void
    {
        $user = $this->getUserByRole(User::ROLE_USER);

        $customers = new CustomerFixtures();
        $customers->setIsVisible(true);
        $customers->setAmount(1);
        $customers = $this->importFixture($customers);

        $projects = new ProjectFixtures();
        $projects->setCustomers($customers);
        $projects->setIsVisible(true);
        $projects->setAmount(1);
        $projects = $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setIsGlobal(true);
        $activities->setIsVisible(true);
        $activities->setAmount(2);
        $activities = $this->importFixture($activities);

        $timesheets = new TimesheetFixtures();
        $timesheets->setUser($user);
        $timesheets->setProjects($projects);
        $timesheets->setActivities($activities);
        $timesheets->setAmount(1);
        $timesheets->setCallback(function (Timesheet $timesheet) use ($activities): void {
            $timesheet->setActivity($activities[0]);
            $timesheet->setBegin(new \DateTime('2020-05-11 10:00:00'));
            $timesheet->setEnd(null);
        });
        $this->importFixture($timesheets);

        $client = $this->getClientForAuthenticatedUser();
        $url = '/quick_entry/?date=2020-05-11';
        $this->request($client, $url);
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=quick_entry_form]')->form();
        $values = $form->getPhpValues();

        $changed = false;
        foreach ($values['quick_entry_form']['rows'] as $row => $rowValues) {
            foreach ($rowValues['timesheets'] as $cell) {
                if (($cell['was_running'] ?? '0') === '1') {
                    $values['quick_entry_form']['rows'][$row]['activity'] = (string) $activities[1]->getId();
                    $changed = true;
                }
            }
        }
        self::assertTrue($changed, 'The running record must be rendered with was_running=1');

        $client->request('POST', $this->createUrl($url), $values);

        $timesheets = $this->findTimesheets($user);
        self::assertCount(1, $timesheets);
        self::assertNull($timesheets[0]->getEnd(), 'The record must still be running');
        self::assertSame($activities[1]->getId(), $timesheets[0]->getActivity()?->getId());
    }

    /**
     * Control: deliberately clearing a stopped record (was_running=0) still deletes it.
     */
    public function testClearedStoppedRecordIsDeleted(): void
    {
        $user = $this->prepareOwnTimesheet();
        $client = $this->getClientForAuthenticatedUser();

        $this->submitClearedCell($client, '0');

        self::assertCount(0, $this->findTimesheets($user));
    }

    /**
     * Loads the weekly form for the week of 2020-05-11, clears the cell of the
     * existing record and submits it with the given was_running marker.
     *
     * @return array<string, mixed> the submitted form values
     */
    private function submitClearedCell(HttpKernelBrowser $client, string $wasRunning): array
    {
        $url = '/quick_entry/?date=2020-05-11';
        $this->request($client, $url);
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=quick_entry_form]')->form();
        $values = $form->getPhpValues();

        $cleared = false;
        foreach ($values['quick_entry_form']['rows'] as $row => $rowValues) {
            foreach ($rowValues['timesheets'] as $day => $cell) {
                if (($cell['duration'] ?? '') !== '') {
                    $values['quick_entry_form']['rows'][$row]['timesheets'][$day]['duration'] = '';
                    $values['quick_entry_form']['rows'][$row]['timesheets'][$day]['was_running'] = $wasRunning;
                    $cleared = true;
                }
            }
        }
        self::assertTrue($cleared, 'The existing record must be rendered with a duration');

        $client->request('POST', $this->createUrl($url), $values);

        return $values;
    }

    private function prepareOwnTimesheet(): User
    {
        $user = $this->getUserByRole(User::ROLE_USER);

        $customers = new CustomerFixtures();
        $customers->setIsVisible(true);
        $customers->setAmount(1);
        $customers = $this->importFixture($customers);

        $projects = new ProjectFixtures();
        $projects->setCustomers($customers);
        $projects->setIsVisible(true);
        $projects->setAmount(1);
        $projects = $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setIsGlobal(true);
        $activities->setIsVisible(true);
        $activities->setAmount(1);
        $activities = $this->importFixture($activities);

        $timesheets = new TimesheetFixtures();
        $timesheets->setUser($user);
        $timesheets->setProjects($projects);
        $timesheets->setActivities($activities);
        $timesheets->setAmount(1);
        $timesheets->setCallback(function (Timesheet $timesheet): void {
            $timesheet->setBegin(new \DateTime('2020-05-11 10:00:00'));
            $timesheet->setEnd(new \DateTime('2020-05-11 11:00:00'));
            $timesheet->setDuration(3600);
        });
        $this->importFixture($timesheets);

        return $user;
    }

    /**
     * @return array<Timesheet>
     */
    private function findTimesheets(User $user): array
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(Timesheet::class)->findBy(['user' => $user->getId()]);
    }

    /**
     * Creates a team, whose teamlead is the ROLE_TEAMLEAD user and which contains the
     * ROLE_USER user with one existing timesheet in the week of 2020-05-11.
     */
    private function prepareTeamWithVictim(bool $allowCreateOther): User
    {
        $em = $this->getEntityManager();

        $permissionService = self::getContainer()->get(PermissionService::class);
        self::assertInstanceOf(PermissionService::class, $permissionService);

        $role = (new Role())->setName(User::ROLE_TEAMLEAD);
        $em->persist($role);
        $permissionService->saveRolePermission(
            (new RolePermission())->setRole($role)->setPermission('create_other_timesheet')->setAllowed($allowCreateOther)
        );

        $attacker = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $victim = $this->getUserByRole(User::ROLE_USER);

        $team = new Team('GHSA-2w7f team');
        $team->addTeamlead($attacker);
        $team->addUser($victim);
        $em->persist($team);
        $em->flush();

        $customers = new CustomerFixtures();
        $customers->setIsVisible(true);
        $customers->setAmount(1);
        $customers = $this->importFixture($customers);

        $projects = new ProjectFixtures();
        $projects->setCustomers($customers);
        $projects->setIsVisible(true);
        $projects->setAmount(1);
        $projects = $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setIsGlobal(true);
        $activities->setIsVisible(true);
        $activities->setAmount(1);
        $activities = $this->importFixture($activities);

        $timesheets = new TimesheetFixtures();
        $timesheets->setUser($victim);
        $timesheets->setProjects($projects);
        $timesheets->setActivities($activities);
        $timesheets->setAmount(1);
        $timesheets->setCallback(function (Timesheet $timesheet): void {
            $timesheet->setBegin(new \DateTime('2020-05-11 10:00:00'));
            $timesheet->setEnd(new \DateTime('2020-05-11 11:00:00'));
            $timesheet->setDuration(3600);
        });
        $this->importFixture($timesheets);

        return $victim;
    }

    /**
     * A teamlead can open the weekly hours of his team members, but he must not see their
     * records for projects and activities, which are limited to teams he is not part of.
     */
    public function testQuickEntryHidesRecordsOfForeignTeams(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();

        $this->request($client, '/quick_entry/?user=' . $member->getId() . '&date=2020-05-13');
        self::assertTrue($client->getResponse()->isSuccessful());
        $option = $client->getCrawler()->filterXPath("//select[@id='user']/option[@selected]");
        self::assertEquals($member->getId(), $option->attr('value'));

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString('Own project', $content);
        self::assertStringNotContainsString('Foreign project', $content);
        self::assertStringNotContainsString('Foreign activity', $content);
        self::assertStringNotContainsString('Restricted activity', $content);
    }

    /**
     * Control for testQuickEntryHidesRecordsOfForeignTeams(): users see all of their own
     * records, even if they do not have access to the project (like in their own timesheet).
     */
    public function testQuickEntryShowsOwnRecordsOfForeignTeams(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $this->createTeamRestrictedTimesheets();

        $this->request($client, '/quick_entry/?date=2020-05-13');
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString('Lost project', $content);
        self::assertStringContainsString('Lost activity', $content);
    }

    /**
     * Own records for projects without access can still be changed, but neither can the row be moved to
     * another project, nor can another row be moved to a project without access.
     */
    public function testQuickEntrySavesOwnRecordsOfForeignTeams(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        [$ownTeam, $foreignTeam] = $this->createOwnAndForeignTeam();
        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $lost = $this->createTeamTimesheet($teamlead, 'Lost project', 'Lost activity', [$foreignTeam]);
        $own = $this->createTeamTimesheet($teamlead, 'Own project', 'Own activity', [$ownTeam]);
        $lostProjectId = $lost->getProject()?->getId();
        $ownProjectId = $own->getProject()?->getId();

        $this->request($client, '/quick_entry/?date=2020-05-13');
        self::assertTrue($client->getResponse()->isSuccessful());

        $crawler = $client->getCrawler();
        $lostSelect = $crawler->filterXPath(\sprintf("//select[contains(@name, '[project]')][.//option[@selected and @value='%s']]", $lostProjectId));
        self::assertCount(1, $lostSelect);
        self::assertNotNull($lostSelect->attr('disabled'));
        // no other row offers the project
        self::assertCount(1, $crawler->filterXPath(\sprintf("//select[contains(@name, '[project]')]//option[@value='%s']", $lostProjectId)));

        $ownSelect = $crawler->filterXPath(\sprintf("//select[contains(@name, '[project]')][.//option[@selected and @value='%s']]", $ownProjectId));
        self::assertCount(1, $ownSelect);
        self::assertNull($ownSelect->attr('disabled'));

        self::assertSame(1, preg_match('/\[rows\]\[(\d+)\]/', (string) $lostSelect->attr('name'), $matches));
        $lostRow = (int) $matches[1];

        $form = $crawler->filter('form[name=quick_entry_form]')->form();
        $values = $form->getPhpValues();
        // wednesday is the third column
        $values['quick_entry_form']['rows'][$lostRow]['timesheets'][2]['duration'] = '2:30';
        // manipulated request: a locked row must ignore the submitted project
        $values['quick_entry_form']['rows'][$lostRow]['project'] = $ownProjectId;
        $this->request($client, '/quick_entry/?date=2020-05-13', 'POST', $values);
        self::assertTrue($client->getResponse()->isRedirect(), 'Saving own records failed');

        $em = $this->getEntityManager();
        $em->clear();
        $saved = $em->getRepository(Timesheet::class)->find($lost->getId());
        self::assertInstanceOf(Timesheet::class, $saved);
        self::assertSame(9000, $saved->getDuration());
        self::assertSame($lostProjectId, $saved->getProject()?->getId());
        self::assertSame('Lost activity', $saved->getActivity()?->getName());

        // manipulated request: move the accessible record to the foreign project
        self::assertSame(1, preg_match('/\[rows\]\[(\d+)\]/', (string) $ownSelect->attr('name'), $matches));
        $values = $form->getPhpValues();
        $values['quick_entry_form']['rows'][(int) $matches[1]]['project'] = $lostProjectId;
        $this->request($client, '/quick_entry/?date=2020-05-13', 'POST', $values);
        self::assertFalse($client->getResponse()->isRedirect(), 'Record was moved to a foreign project');

        $em = $this->getEntityManager();
        $em->clear();
        $saved = $em->getRepository(Timesheet::class)->find($own->getId());
        self::assertInstanceOf(Timesheet::class, $saved);
        self::assertSame($ownProjectId, $saved->getProject()?->getId());
    }
}
