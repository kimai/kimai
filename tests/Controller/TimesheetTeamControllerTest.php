<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller;

use App\Entity\Timesheet;
use App\Entity\TimesheetMeta;
use App\Entity\User;
use App\Form\Type\TagsType;
use App\Tests\DataFixtures\TagFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\Timesheet\DateTimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class TimesheetTeamControllerTest extends AbstractControllerBaseTestCase
{
    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/team/timesheet/');
    }

    public function testIsSecureForRole(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/team/timesheet/');
    }

    public function testIndexAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $this->assertAccessIsGranted($client, '/team/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        // there are no records by default in the test database
        $this->assertHasNoEntriesWithFilter($client);

        $this->assertPageActions($client, [
            'create create-ts modal-ajax-form' => $this->createUrl('/team/timesheet/create'),
            'multi-user create-ts-mu modal-ajax-form' => $this->createUrl('/team/timesheet/create_mu'),
            'dropdown-item action-csv toolbar-action' => $this->createUrl('/team/timesheet/export/csv'),
            'dropdown-item action-print toolbar-action' => $this->createUrl('/team/timesheet/export/print'),
            'dropdown-item action-pdf toolbar-action' => $this->createUrl('/team/timesheet/export/pdf'),
            'dropdown-item action-xlsx toolbar-action' => $this->createUrl('/team/timesheet/export/xlsx'),
        ]);
    }

    public function testIndexActionWithQuery(): void
    {
        // Switching the user is not allowed for TEAMLEADs but ONLLY for admin and super-admins
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $start = new \DateTime('first day of this month');

        $user = $this->getUserByRole(User::ROLE_USER);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(10);
        $fixture->setAmountRunning(3);
        $fixture->setUser($user);
        $fixture->setStartDate($start);
        $this->importFixture($fixture);

        $this->request($client, '/team/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $dateRange = $this->formatDateRange($start, new \DateTime('last day of this month'));

        $form = $client->getCrawler()->filter('form.searchform')->form();
        $client->submit($form, [
            'state' => 1,
            'users' => [$user->getId()],
            'size' => 25,
            'daterange' => $dateRange,
            'customers' => [],
        ]);

        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasDataTable($client);
        $this->assertDataTableRowCount($client, 'datatable_timesheet_admin', 13);

        // make sure the recording css class exist on tr for targeting running record rows
        $node = $client->getCrawler()->filter('section.content div.datatable_timesheet_admin table.dataTable tbody tr.recording');
        self::assertEquals(3, $node->count());
    }

    public function testIndexActionWithSearchTermQuery(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $start = new \DateTime('first day of this month');

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(5);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setStartDate($start);
        $fixture->setCallback(function (Timesheet $timesheet): void {
            $timesheet->setDescription('I am a foobar with tralalalala some more content');
            $timesheet->setMetaField((new TimesheetMeta())->setName('location')->setValue('homeoffice'));
            $timesheet->setMetaField((new TimesheetMeta())->setName('feature')->setValue('timetracking'));
        });
        $this->importFixture($fixture);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(5);
        $fixture->setAmountRunning(5);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setStartDate($start);
        $this->importFixture($fixture);

        $this->request($client, '/team/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form.searchform')->form();
        $client->submit($form, [
            'searchTerm' => 'location:homeoffice foobar',
        ]);

        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasDataTable($client);
        $this->assertDataTableRowCount($client, 'datatable_timesheet_admin', 5);
    }

    public function testExportAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(7);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setStartDate(new \DateTime('-10 days'));
        $this->importFixture($fixture);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(3);
        $fixture->setUser($this->getUserByRole(User::ROLE_TEAMLEAD));
        $fixture->setStartDate(new \DateTime('-10 days'));
        $this->importFixture($fixture);

        $this->request($client, '/team/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $dateRange = $this->formatDateRange(new \DateTime('-10 days'), new \DateTime());

        $form = $client->getCrawler()->filter('form.searchform')->form();
        $form->getNode()->setAttribute('action', $this->createUrl('/team/timesheet/export/print'));
        $client->submit($form, [
            'state' => 1,
            'daterange' => $dateRange,
            'customers' => [],
        ]);

        self::assertTrue($client->getResponse()->isSuccessful());

        $node = $client->getCrawler()->filter('body');
        /** @var \DOMElement $body */
        $body = $node->getNode(0);
        self::assertEquals('invoice_print', $body->getAttribute('class'));

        $result = $node->filter('section.invoice table.table tbody tr');
        self::assertEquals(10, \count($result));
    }

    public function testExporterNotFoundAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->request($client, '/team/timesheet/export/notfound');
        $this->assertRouteNotFound($client);
    }

    public function testCreateAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->request($client, '/team/timesheet/create');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_admin_edit_form]')->form();
        $client->submit($form, [
            'timesheet_admin_edit_form' => [
                'description' => 'Testing is fun!',
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->findAll()[0];
        self::assertInstanceOf(\DateTime::class, $timesheet->getBegin());
        self::assertNull($timesheet->getEnd());
        self::assertEquals('Testing is fun!', $timesheet->getDescription());
        self::assertEquals(0, $timesheet->getRate());
        self::assertNull($timesheet->getHourlyRate());
        self::assertNull($timesheet->getFixedRate());
    }

    public function testCreateForMultipleUsersAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $fixture = new TagFixtures();
        $fixture->importAmount(TagsType::MAX_AMOUNT_SELECT);
        $this->importFixture($fixture);

        $this->request($client, '/team/timesheet/create_mu');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_user_edit_form]')->form();
        $client->submit($form, [
            'timesheet_multi_user_edit_form' => [
                'description' => 'Testing is more fun!',
                'project' => 1,
                'activity' => 1,
                'teams' => '1',
                'tags' => 'test,1234,foo-bar',
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(2, $timesheets);
        foreach ($timesheets as $timesheet) {
            self::assertInstanceOf(\DateTime::class, $timesheet->getBegin());
            self::assertNull($timesheet->getEnd());
            self::assertEquals('Testing is more fun!', $timesheet->getDescription());
            self::assertEquals(0, $timesheet->getRate());
            self::assertNull($timesheet->getHourlyRate());
            self::assertNull($timesheet->getFixedRate());
            self::assertEquals(['test', '1234', 'foo-bar'], $timesheet->getTagsAsArray());
        }
    }

    public function testCreateForMultipleUsersActionWithBillableMode(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $this->request($client, '/team/timesheet/create_mu');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_user_edit_form]')->form();
        $client->submit($form, [
            'timesheet_multi_user_edit_form' => [
                'description' => 'Testing is not billable!',
                'project' => 1,
                'activity' => 1,
                'teams' => '1',
                'billableMode' => Timesheet::BILLABLE_NO,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(2, $timesheets);
        foreach ($timesheets as $timesheet) {
            self::assertEquals('Testing is not billable!', $timesheet->getDescription());
            self::assertFalse($timesheet->isBillable());
        }
    }

    public function testCreateForMultipleUsersActionWithoutUserOrTeam(): void
    {
        $begin = new \DateTime();
        $end = new \DateTime('+1 hour');
        $data = [
            'timesheet_multi_user_edit_form' => [
                'description' => 'Testing is more fun!',
                'project' => 1,
                'activity' => 1,
                // make sure the default validation for timesheets is applied as well
                'begin_date' => $this->formatDate($begin),
                'begin_time' => $this->formatTime($begin),
                'end_time' => $this->formatTime($end),
            ]
        ];

        $this->assertFormHasValidationError(
            User::ROLE_ADMIN,
            '/team/timesheet/create_mu',
            'form[name=timesheet_multi_user_edit_form]',
            $data,
            ['#timesheet_multi_user_edit_form_users', '#timesheet_multi_user_edit_form_teams']
        );
    }

    public function testEditAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $this->setSystemConfiguration('timesheet.rules.long_running_duration', '1440');

        $user = $this->getUserByRole(User::ROLE_USER);
        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(10);
        $fixture->setUser($user);
        $fixture->setFixedStartDate(new \DateTime('-2 hours'));
        $timesheets = $this->importFixture($fixture);
        $id = $timesheets[0]->getId();

        $fixture = new TagFixtures();
        $fixture->importAmount(TagsType::MAX_AMOUNT_SELECT);
        $this->importFixture($fixture);

        $this->request($client, '/team/timesheet/' . $id . '/edit');

        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());

        self::assertStringContainsString(
            'href="https://www.kimai.org/documentation/timesheet.html',
            $response->getContent(),
            'Could not find link to documentation'
        );

        $form = $client->getCrawler()->filter('form[name=timesheet_admin_edit_form]')->form();
        $client->submit($form, [
            'timesheet_admin_edit_form' => [
                'description' => 'foo-bar',
                'tags' => 'foo,bar, testing, hello world,,',
                'user' => $teamlead->getId()
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSaveSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->find($id);
        self::assertEquals('foo-bar', $timesheet->getDescription());
        self::assertEquals($teamlead->getId(), $timesheet->getUser()->getId());
    }

    public function testMultiDeleteAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $user = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(10);
        $fixture->setUser($user);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/team/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $node = $form->getFormNode();
        $node->setAttribute('action', $this->createUrl('/team/timesheet/multi-delete'));

        $em = $this->getEntityManager();
        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(10, $timesheets);
        $ids = [];
        foreach ($timesheets as $timesheet) {
            $ids[] = $timesheet->getId();
        }

        $client->submit($form, [
            'multi_update_table' => [
                'entities' => implode(',', $ids)
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));
        $client->followRedirect();

        $em->clear();
        self::assertEquals(0, $em->getRepository(Timesheet::class)->count([]));
    }

    public function testMultiUpdate(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        $user = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(10);
        $fixture->setUser($user);
        $this->importFixture($fixture);

        $fixture = new TagFixtures();
        $fixture->importAmount(TagsType::MAX_AMOUNT_SELECT);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/team/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $node = $form->getFormNode();
        $node->setAttribute('action', $this->createUrl('/team/timesheet/multi-update'));

        $em = $this->getEntityManager();
        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(10, $timesheets);
        $ids = [];
        foreach ($timesheets as $timesheet) {
            self::assertFalse($timesheet->isExported());
            self::assertEquals($user->getId(), $timesheet->getUser()->getId());
            $ids[] = $timesheet->getId();
        }
        // FIXME
        $client->submit($form, [
            'multi_update_table' => [
                'entities' => implode(',', $ids)
            ]
        ]);
        self::assertTrue($client->getResponse()->isSuccessful());

        $newUser = $this->getUserByRole(User::ROLE_USER);
        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        $client->submit($form, [
            'timesheet_multi_update' => [
                'user' => $newUser->getId(),
                'exported' => true,
                'replaceTags' => true,
                'tags' => 'test, foo-bar, tralalala',
                'hourlyRate' => 13.78,
            ]
        ]);

        $em->clear();

        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(10, $timesheets);
        foreach ($timesheets as $timesheet) {
            self::assertCount(3, $timesheet->getTags());
            self::assertEquals($newUser->getId(), $timesheet->getUser()->getId());
            self::assertTrue($timesheet->isExported());
            self::assertGreaterThan(0, $timesheet->getRate());
        }
    }

    public function testDuplicateAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $dateTime = new DateTimeFactory(new \DateTimeZone('Europe/London'));

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setAmountRunning(0);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setStartDate($dateTime->createDateTime());
        $fixture->setCallback(function (Timesheet $timesheet): void {
            $timesheet->setDescription('Testing is fun!');
            $begin = clone $timesheet->getBegin();
            $begin->setTime(0, 0, 0);
            $timesheet->setBegin($begin);
            $end = clone $timesheet->getBegin();
            $end->modify('+ 8 hours');
            $timesheet->setEnd($end);
            $timesheet->setFixedRate(2016);
            $timesheet->setHourlyRate(127);
        });

        /** @var Timesheet[] $ids */
        $ids = $this->importFixture($fixture);
        $newId = $ids[0]->getId();

        $this->request($client, '/team/timesheet/' . $newId . '/duplicate');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_admin_edit_form]')->form();
        $client->submit($form, $form->getPhpValues());

        $this->assertIsRedirect($client, $this->createUrl('/team/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->find($newId++);
        self::assertInstanceOf(\DateTime::class, $timesheet->getBegin());
        self::assertEquals('Europe/London', $timesheet->getBegin()->getTimezone()->getName());
        self::assertEquals('Testing is fun!', $timesheet->getDescription());
        self::assertEquals(2016, $timesheet->getRate());
        self::assertEquals(127, $timesheet->getHourlyRate());
        self::assertEquals(2016, $timesheet->getFixedRate());
        self::assertEquals(2016, $timesheet->getRate());
    }

    /**
     * Creates a stopped record of two hours in "time-clock" mode, where users must not change their times.
     */
    private function importPunchModeTimesheet(string $role): Timesheet
    {
        $this->setSystemConfiguration('timesheet.mode', 'punch');

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setAmountRunning(0);
        $fixture->setUser($this->getUserByRole($role));
        $fixture->setCallback(function (Timesheet $timesheet): void {
            $begin = new \DateTime('yesterday 10:00', $timesheet->getBegin()?->getTimezone());
            $timesheet->setBegin($begin);
            $timesheet->setEnd((clone $begin)->modify('+2 hours'));
            $timesheet->setDuration(7200);
        });

        $timesheets = $this->importFixture($fixture);
        self::assertCount(1, $timesheets);
        self::assertInstanceOf(Timesheet::class, $timesheets[0]);

        return $timesheets[0];
    }

    private function assertTimesheetIsUnchanged(int $id): void
    {
        $em = $this->getEntityManager();
        $em->clear();

        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(1, $timesheets);
        self::assertSame($id, $timesheets[0]->getId());
        self::assertSame(7200, $timesheets[0]->getDuration());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getTimeFieldRoutes(): iterable
    {
        yield 'edit GET' => ['edit', 'GET'];
        yield 'edit POST' => ['edit', 'POST'];
        yield 'duplicate GET' => ['duplicate', 'GET'];
        yield 'duplicate POST' => ['duplicate', 'POST'];
    }

    /**
     * The team forms always contain the time fields, so regular users must not reach them for their own records.
     *
     * @see https://www.kimai.org/en/security/ghsa-jmp5-p3j7-29fv
     */
    #[DataProvider('getTimeFieldRoutes')]
    public function testOwnRecordIsDeniedForUser(string $action, string $method): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $id = $this->importPunchModeTimesheet(User::ROLE_USER)->getId();
        self::assertIsInt($id);

        // the regular form is accessible, but does not contain the time fields
        $this->assertAccessIsGranted($client, '/timesheet/' . $id . '/' . $action);
        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        self::assertFalse($form->has('timesheet_edit_form[begin_date]'));
        self::assertFalse($form->has('timesheet_edit_form[begin_time]'));
        self::assertFalse($form->has('timesheet_edit_form[end_time]'));
        self::assertFalse($form->has('timesheet_edit_form[duration]'));

        $this->request($client, '/team/timesheet/' . $id . '/' . $action, $method);
        self::assertSame(403, $client->getResponse()->getStatusCode());
        $this->assertAccessDenied($client);
        $this->assertTimesheetIsUnchanged($id);
    }

    /**
     * Seeing the records of other users is not enough to change the times of the own records.
     *
     * @see https://www.kimai.org/en/security/ghsa-jmp5-p3j7-29fv
     */
    #[DataProvider('getTimeFieldRoutes')]
    public function testOwnRecordIsDeniedWithViewOtherPermission(string $action, string $method): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->grantPermissions(User::ROLE_USER, 'ROLE_VIEW_OTHER', ['view_other_timesheet']);
        $id = $this->importPunchModeTimesheet(User::ROLE_USER)->getId();
        self::assertIsInt($id);

        // the listing must link to the regular forms, as the team forms are not accessible
        $this->assertAccessIsGranted($client, '/team/timesheet/');
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString($this->createUrl('/timesheet/' . $id . '/' . $action), $content);
        self::assertStringNotContainsString($this->createUrl('/team/timesheet/' . $id . '/' . $action), $content);

        $this->request($client, '/team/timesheet/' . $id . '/' . $action, $method);
        self::assertSame(403, $client->getResponse()->getStatusCode());
        $this->assertAccessDenied($client);
        $this->assertTimesheetIsUnchanged($id);
    }

    /**
     * Teamleads may change the times of other users, so the time fields are available in every tracking mode.
     */
    #[DataProvider('getTimeFieldRoutes')]
    public function testTimeFieldsAreAvailableForTeamlead(string $action, string $method): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $id = $this->importPunchModeTimesheet(User::ROLE_TEAMLEAD)->getId();
        self::assertIsInt($id);

        $this->request($client, '/team/timesheet/' . $id . '/' . $action, $method);
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_admin_edit_form]')->form();
        self::assertTrue($form->has('timesheet_admin_edit_form[begin_date]'));
        self::assertTrue($form->has('timesheet_admin_edit_form[begin_time]'));
        self::assertTrue($form->has('timesheet_admin_edit_form[end_time]'));
        self::assertTrue($form->has('timesheet_admin_edit_form[duration]'));
    }
}
