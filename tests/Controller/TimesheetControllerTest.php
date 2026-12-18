<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\TimesheetMeta;
use App\Entity\User;
use App\Form\Type\TagsType;
use App\Tests\DataFixtures\ActivityFixtures;
use App\Tests\DataFixtures\TagFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\Tests\Mocks\TimesheetTestMetaFieldSubscriberMock;
use App\Timesheet\DateTimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

#[Group('integration')]
class TimesheetControllerTest extends AbstractControllerBaseTestCase
{
    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/timesheet/');
    }

    public function testIndexAction(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $this->request($client, '/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        // there are no records by default in the test database
        $this->assertHasNoEntriesWithFilter($client);
        $this->assertPageActions($client, [
            'create modal-ajax-form' => $this->createUrl('/timesheet/create'),
            'dropdown-item action-csv toolbar-action' => $this->createUrl('/timesheet/export/csv'),
            'dropdown-item action-print toolbar-action' => $this->createUrl('/timesheet/export/print'),
            'dropdown-item action-pdf toolbar-action' => $this->createUrl('/timesheet/export/pdf'),
            'dropdown-item action-xlsx toolbar-action' => $this->createUrl('/timesheet/export/xlsx'),
        ]);
    }

    public function testIndexActionWithQuery(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $start = new \DateTime('first day of this month');

        $fixture = new TagFixtures();
        $fixture->importAmount(TagsType::MAX_AMOUNT_SELECT);
        $fixture->addTagNameToCreate('bar');
        $this->importFixture($fixture);

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(5);
        $fixture->setAmountRunning(2);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setStartDate($start);
        $fixture->setTags(['foo']);
        $this->importFixture($fixture);

        $this->request($client, '/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $dateRange = $this->formatDateRange($start, new \DateTime('last day of this month'));

        $form = $client->getCrawler()->filter('form.searchform')->form();
        $client->submit($form, [
            'state' => 1,
            'size' => 25,
            'daterange' => $dateRange,
            'customers' => [1],
            'projects' => [1],
            'activities' => [1],
            'tags' => 'foo',
        ]);

        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasDataTable($client);
        $this->assertDataTableRowCount($client, 'datatable_timesheet', 7);

        // make sure the recording css class exist on tr for targeting running record rows
        $node = $client->getCrawler()->filter('section.content div.datatable_timesheet table.dataTable tbody tr.recording');
        self::assertEquals(2, $node->count());
    }

    public function testIndexActionWithSearchTermQuery(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $start = new \DateTime('first day of this month');

        $fixture = new TagFixtures();
        $fixture->addTagNameToCreate('bar');
        $fixture->addTagNameToCreate('foo');
        /** @var array<Tag> $tags */
        $tags = $this->importFixture($fixture);
        $id = $tags[1]->getId();

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(5);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setStartDate($start);
        $fixture->setCallback(function (Timesheet $timesheet) use ($tags): void {
            $timesheet->setDescription('I am a foobar with tralalalala some more content');
            $timesheet->setMetaField((new TimesheetMeta())->setName('location')->setValue('homeoffice'));
            $timesheet->setMetaField((new TimesheetMeta())->setName('feature')->setValue('timetracking'));
            $timesheet->addTag($tags[1]);
        });
        $this->importFixture($fixture);

        $fixture = new TimesheetFixtures($this->getUserByRole(User::ROLE_USER), 5);
        $fixture->setAmountRunning(5);
        $fixture->setStartDate($start);
        $this->importFixture($fixture);

        $this->request($client, '/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form.searchform')->form();
        $client->submit($form, [
            'searchTerm' => 'location:homeoffice foobar',
            'tags' => [$id],
        ]);

        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasDataTable($client);
        $this->assertDataTableRowCount($client, 'datatable_timesheet', 5);
    }

    public function testExportAction(): void
    {
        $client = $this->getClientForAuthenticatedUser();

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(15);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setCallback(function (Timesheet $timesheet): void {
            $duration = rand(3600, 36000);
            $begin = new \DateTime('-15 days');
            $end = clone $begin;
            $end->modify('+' . $duration . ' seconds');
            $timesheet->setBegin($begin);
            $timesheet->setEnd($end);
        });
        $this->importFixture($fixture);

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(5);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setStartDate(new \DateTime('-10 days'));
        $this->importFixture($fixture);

        $this->request($client, '/timesheet/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $dateRange = $this->formatDateRange(new \DateTime('-10 days'), new \DateTime());

        $form = $client->getCrawler()->filter('form.searchform')->form();
        $form->getNode()->setAttribute('action', $this->createUrl('/timesheet/export/print'));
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
        self::assertEquals(5, \count($result));
    }

    public function testExporterNotFoundAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->request($client, '/timesheet/export/notfound');
        $this->assertRouteNotFound($client);
    }

    public function testCreateAction(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $this->request($client, '/timesheet/create');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'description' => 'Testing is fun!',
                // begin is always pre-filled with the current datetime
                // 'begin' => null,
                // end must be allowed to be null, to start a record
                // there was a bug with end a mandatory field, so we manually set this field to be empty
                'end_time' => null,
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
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

    /**
     * Submits the create form as if it had been opened 10 minutes ago, with the begin that was prefilled then.
     *
     * @param array<string, mixed> $values
     */
    private function submitCreateFormOpenedEarlier(HttpKernelBrowser $client, array $values = []): \DateTime
    {
        $this->request($client, '/timesheet/create');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        self::assertTrue($form->has('timesheet_edit_form[begin_prefilled]'));
        $value = $form->getValues()['timesheet_edit_form[begin_prefilled]'];
        self::assertIsString($value);
        $prefilled = \DateTime::createFromFormat('Y-m-d H:i', $value);
        self::assertInstanceOf(\DateTime::class, $prefilled);

        $opened = (clone $prefilled)->modify('-10 minutes');
        $client->submit($form, [
            'timesheet_edit_form' => array_merge([
                'begin_prefilled' => $opened->format('Y-m-d H:i'),
                'begin_date' => $opened->format('m/d/Y'),
                'begin_time' => $opened->format('h:i A'),
                'end_time' => null,
                'project' => 1,
                'activity' => 1,
            ], $values)
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        $this->assertHasFlashSuccess($client);

        return $opened;
    }

    private function getCreatedTimesheet(): Timesheet
    {
        /** @var Timesheet $timesheet */
        $timesheet = $this->getEntityManager()->getRepository(Timesheet::class)->findAll()[0];

        return $timesheet;
    }

    private function getCreatedBegin(Timesheet $timesheet): \DateTime
    {
        $begin = $timesheet->getBegin();
        self::assertInstanceOf(\DateTime::class, $begin);

        return $begin;
    }

    public function testCreateActionWithUnchangedPrefilledBeginStartsWhenSaved(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $opened = $this->submitCreateFormOpenedEarlier($client);

        $timesheet = $this->getCreatedTimesheet();
        self::assertNull($timesheet->getEnd());
        // the begin prepared for the save request, not the minute when the form was opened
        $begin = $this->getCreatedBegin($timesheet);
        self::assertNotEquals($opened->format('Y-m-d H:i'), $begin->format('Y-m-d H:i'));
        self::assertLessThan(120, abs(time() - $begin->getTimestamp()));
    }

    public function testCreateActionWithChangedBeginKeepsTheBegin(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $typed = new \DateTime('-20 minutes');
        $this->submitCreateFormOpenedEarlier($client, [
            'begin_date' => $typed->format('m/d/Y'),
            'begin_time' => $typed->format('h:i A'),
        ]);

        $timesheet = $this->getCreatedTimesheet();
        self::assertNull($timesheet->getEnd());
        self::assertEquals($typed->format('Y-m-d H:i') . ':00', $this->getCreatedBegin($timesheet)->format('Y-m-d H:i:s'));
    }

    public function testCreateActionWithUnchangedPrefilledBeginAndDurationKeepsTheBegin(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $opened = $this->submitCreateFormOpenedEarlier($client, ['duration' => '01:00']);

        $timesheet = $this->getCreatedTimesheet();
        self::assertInstanceOf(\DateTime::class, $timesheet->getEnd());
        self::assertEquals($opened->format('Y-m-d H:i') . ':00', $this->getCreatedBegin($timesheet)->format('Y-m-d H:i:s'));
        self::assertEquals(3600, $timesheet->getDuration());
    }

    public function testCreateActionWithBeginFromRequestHasNoPrefilledBegin(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $this->request($client, '/timesheet/create?begin=2018-12-31');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        self::assertTrue($form->has('timesheet_edit_form[begin_prefilled]'));
        $values = $form->getValues();
        self::assertEquals('', $values['timesheet_edit_form[begin_prefilled]']);
        self::assertEquals('12/31/2018', $values['timesheet_edit_form[begin_date]']);

        $client->submit($form, [
            'timesheet_edit_form' => [
                'end_time' => null,
                'project' => 1,
                'activity' => 1,
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));

        $timesheet = $this->getCreatedTimesheet();
        self::assertEquals('2018-12-31', $this->getCreatedBegin($timesheet)->format('Y-m-d'));
    }

    public function testEditActionHasNoPrefilledBegin(): void
    {
        $client = $this->getClientForAuthenticatedUser();

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $timesheets = $this->importFixture($fixture);

        $this->request($client, '/timesheet/' . $timesheets[0]->getId() . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        self::assertFalse($form->has('timesheet_edit_form[begin_prefilled]'));
    }

    #[DataProvider('getTestDataForDurationValues')]
    public function testCreateActionWithDurationValues($beginDate, $beginTime, $end, $duration, $expectedDuration, $expectedEnd): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $this->request($client, '/timesheet/create');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'description' => 'Testing is fun!',
                'begin_date' => $beginDate,
                'begin_time' => $beginTime,
                'end_time' => $end,
                'duration' => $duration,
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->findAll()[0];
        self::assertInstanceOf(\DateTime::class, $timesheet->getBegin());
        self::assertInstanceOf(\DateTime::class, $timesheet->getEnd());
        self::assertEquals($expectedDuration, $timesheet->getDuration());
        self::assertEquals($expectedEnd, $timesheet->getEnd()->format('Y-m-d H:i:s'));
        self::assertEquals('Testing is fun!', $timesheet->getDescription());
    }

    public static function getTestDataForDurationValues(): \Generator
    {
        // duration is ignored, because end is set and the duration might come from a rounding rule (by default seconds are rounded down with 1)
        yield ['12/31/2018', '12:00 AM', '02:10 AM', '01:00', 7800, '2018-12-31 02:10:00'];
        yield ['12/31/2018', '12:00 AM', '02:09 AM', '01:00', 7740, '2018-12-31 02:09:00'];
        // if seconds are given: they are first rounded up (default for duration rounding is 1)
        yield ['12/31/2018', '12:00 AM', null, '01:00', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '01:00:10', 3660, '2018-12-31 01:01:00'];
        yield ['12/31/2018', '12:00 AM', null, '1h', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '1h10m', 4200, '2018-12-31 01:10:00'];
        yield ['12/31/2018', '12:00 AM', null, '1h10s', 3660, '2018-12-31 01:01:00'];
        yield ['12/31/2018', '12:00 AM', null, '60m', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '60M1s', 3660, '2018-12-31 01:01:00'];
        yield ['12/31/2018', '12:00 AM', null, '3600s', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '59m60s', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '1', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '1,0', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '1.0', 3600, '2018-12-31 01:00:00'];
        yield ['12/31/2018', '12:00 AM', null, '1.5', 5400, '2018-12-31 01:30:00'];
        yield ['12/31/2018', '12:00 AM', null, '1,25', 4500, '2018-12-31 01:15:00'];
    }

    public function testCreateActionShowsMetaFields(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        /** @var EventDispatcher $dispatcher */
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->addSubscriber(new TimesheetTestMetaFieldSubscriberMock());
        $this->request($client, '/timesheet/create');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        self::assertTrue($form->has('timesheet_edit_form[metaFields][metatestmock][value]'));
        self::assertTrue($form->has('timesheet_edit_form[metaFields][foobar][value]'));
        self::assertFalse($form->has('timesheet_edit_form[metaFields][0][value]'));
    }

    public function testCreateActionDoesNotShowRateFieldsForUser(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $this->request($client, '/timesheet/create');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        self::assertFalse($form->has('timesheet_edit_form[hourlyRate]'));
        self::assertFalse($form->has('timesheet_edit_form[fixedRate]'));
    }

    public static function getTrackingModeTestData(): array
    {
        return [
            ['duration_fixed_begin', User::ROLE_USER, false, false],
            ['duration_fixed_begin', User::ROLE_SUPER_ADMIN, false, false],
            ['punch', User::ROLE_USER, false, false],
            ['punch', User::ROLE_SUPER_ADMIN, false, false],
            ['default', User::ROLE_USER, true, true],
            ['default', User::ROLE_SUPER_ADMIN, true, true],
        ];
    }

    #[DataProvider('getTrackingModeTestData')]
    public function testCreateActionWithTrackingModeHasFieldsForUser(string $trackingMode, string $user, bool $showBeginTime, bool $showEndTime): void
    {
        $client = $this->getClientForAuthenticatedUser($user);
        $this->setSystemConfiguration('timesheet.mode', $trackingMode);
        $this->request($client, '/timesheet/create');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        self::assertEquals($showBeginTime, $form->has('timesheet_edit_form[begin_time]'));
        self::assertEquals($showEndTime, $form->has('timesheet_edit_form[end_time]'));
    }

    public function testCreateActionWithFromAndToValues(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->request($client, '/timesheet/create?from=2018-08-02T20%3A00%3A00&to=2018-08-02T20%3A30%3A00');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'hourlyRate' => 100,
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->findAll()[0];
        self::assertInstanceOf(\DateTime::class, $timesheet->getBegin());
        self::assertInstanceOf(\DateTime::class, $timesheet->getEnd());
        self::assertEquals(50, $timesheet->getRate());

        $expected = new \DateTime('2018-08-02T20:00:00');
        self::assertEquals($expected->format(\DateTimeInterface::ATOM), $timesheet->getBegin()->format(\DateTimeInterface::ATOM));

        $expected = new \DateTime('2018-08-02T20:30:00');
        self::assertEquals($expected->format(\DateTimeInterface::ATOM), $timesheet->getEnd()->format(\DateTimeInterface::ATOM));
    }

    public function testCreateActionWithFromAndToValuesTwice(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->request($client, '/timesheet/create?from=2018-08-02T20%3A00%3A00&to=2018-08-02T20%3A30%3A00');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'hourlyRate' => 100,
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->findAll()[0];
        self::assertInstanceOf(\DateTime::class, $timesheet->getBegin());
        self::assertInstanceOf(\DateTime::class, $timesheet->getEnd());
        self::assertEquals(50, $timesheet->getRate());

        $expected = new \DateTime('2018-08-02T20:00:00');
        self::assertEquals($expected->format(\DateTimeInterface::ATOM), $timesheet->getBegin()->format(\DateTimeInterface::ATOM));

        $expected = new \DateTime('2018-08-02T20:30:00');
        self::assertEquals($expected->format(\DateTimeInterface::ATOM), $timesheet->getEnd()->format(\DateTimeInterface::ATOM));

        // create a second entry that is overlapping
        $this->request($client, '/timesheet/create?from=2018-08-02T20%3A02%3A00&to=2018-08-02T20%3A20%3A00');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'hourlyRate' => 100,
                'project' => 1,
                'activity' => 1,
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);
    }

    public function testCreateActionWithFromAndToValuesTwiceFailsOnOverlappingRecord(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->assertAccessIsGranted($client, '/admin/system-config/');

        $form = $client->getCrawler()->filter('form[name=system_configuration_form_timesheet]')->form();
        $client->submit($form, [
            'system_configuration_form_timesheet' => [
                'configuration' => [
                    ['name' => 'timesheet.mode', 'value' => 'default'],
                    ['name' => 'timesheet.default_begin', 'value' => '08:00'],
                    ['name' => 'timesheet.rules.allow_future_times', 'value' => true],
                    ['name' => 'timesheet.rules.allow_zero_duration', 'value' => true],
                    ['name' => 'timesheet.rules.allow_overlapping_records', 'value' => false],
                    ['name' => 'timesheet.rules.allow_overbooking_budget', 'value' => true],
                    ['name' => 'timesheet.active_entries.hard_limit', 'value' => 1],
                ]
            ]
        ]);

        $begin = new \DateTime('2018-08-02T20:00:00');
        $end = new \DateTime('2018-08-02T20:30:00');

        $fixture = new TimesheetFixtures();
        $fixture->setCallback(function (Timesheet $timesheet) use ($begin, $end): void {
            $timesheet->setBegin($begin);
            $timesheet->setEnd($end);
        });
        $fixture->setAmount(1);
        $fixture->setUser($this->getUserByRole(User::ROLE_SUPER_ADMIN));
        $this->importFixture($fixture);

        // create a second entry that is overlapping - should fail due to the changed config above
        $this->assertHasValidationError(
            $client,
            '/timesheet/create?from=2018-08-02T20%3A02%3A00&to=2018-08-02T20%3A20%3A00',
            'form[name=timesheet_edit_form]',
            [
                'timesheet_edit_form' => [
                    //'hourlyRate' => 100,
                    'project' => 1,
                    'activity' => 1,
                ]
            ],
            ['#timesheet_edit_form_begin_date']
        );
    }

    public function testCreateActionWithOverbookedActivity(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        $fixture = new ActivityFixtures();
        $fixture->setAmount(1);
        $fixture->setIsGlobal(true);
        $fixture->setIsVisible(true);
        $fixture->setCallback(function (Activity $activity): void {
            $activity->setBudget(1000);
            $activity->setTimeBudget(3600);
        });
        $activities = $this->importFixture($fixture);
        /** @var Activity $activity */
        $activity = $activities[0];

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setActivities([$activity]);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $timesheets = $this->importFixture($fixture);
        $id = $timesheets[0]->getId();

        $this->request($client, '/timesheet/' . $id . '/edit');

        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());

        $this->setSystemConfiguration('timesheet.rules.allow_overbooking_budget', false);

        $this->assertHasValidationError(
            $client,
            '/timesheet/' . $id . '/edit',
            'form[name=timesheet_edit_form]',
            [
                'timesheet_edit_form' => [
                    'hourlyRate' => 100,
                    'begin_date' => '02/18/2020',
                    'begin_time' => '01:00 AM',
                    'end_time' => '02:10 AM',
                    'duration' => '01:10',
                    'project' => 1,
                    'activity' => $activity->getId(),
                ]
            ],
            ['#timesheet_edit_form_activity']
        );
    }

    public function testCreateActionWithEmptyDuration(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        $fixture = new ActivityFixtures();
        $fixture->setAmount(1);
        $fixture->setIsGlobal(true);
        $fixture->setIsVisible(true);
        $fixture->setCallback(function (Activity $activity): void {
            $activity->setBudget(1000);
            $activity->setTimeBudget(3600);
        });
        $activities = $this->importFixture($fixture);
        /** @var Activity $activity */
        $activity = $activities[0];

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setActivities([$activity]);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $timesheets = $this->importFixture($fixture);
        $id = $timesheets[0]->getId();

        $this->request($client, '/timesheet/' . $id . '/edit');

        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());

        $this->setSystemConfiguration('timesheet.rules.allow_zero_duration', false);

        $this->assertHasValidationError(
            $client,
            '/timesheet/' . $id . '/edit',
            'form[name=timesheet_edit_form]',
            [
                'timesheet_edit_form' => [
                    'hourlyRate' => 100,
                    'begin_date' => '02/18/2020',
                    'begin_time' => '01:00 AM',
                    'end_time' => '01:00 AM',
                    'duration' => '00:00',
                    'project' => 1,
                    'activity' => $activity->getId(),
                ]
            ],
            ['#timesheet_edit_form_duration']
        );
    }

    public function testCreateActionWithBeginAndEndAndTagValues(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $fixture = new TagFixtures();
        $fixture->importAmount(TagsType::MAX_AMOUNT_SELECT);
        $fixture->addTagNameToCreate('two');
        $this->importFixture($fixture);

        $this->request($client, '/timesheet/create?begin=2018-08-02&end=2018-08-02&tags=one,two,three');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'hourlyRate' => 100,
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->findAll()[0];
        self::assertInstanceOf(\DateTime::class, $timesheet->getBegin());
        self::assertInstanceOf(\DateTime::class, $timesheet->getEnd());
        self::assertEquals(800, $timesheet->getRate());

        $expected = new \DateTime('2018-08-02T10:00:00');
        self::assertEquals($expected->format(\DateTimeInterface::ATOM), $timesheet->getBegin()->format(\DateTimeInterface::ATOM));

        $expected = new \DateTime('2018-08-02T18:00:00');
        self::assertEquals($expected->format(\DateTimeInterface::ATOM), $timesheet->getEnd()->format(\DateTimeInterface::ATOM));

        self::assertEquals(['two'], $timesheet->getTagsAsArray());
    }

    public function testCreateActionWithDescription(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $this->request($client, '/timesheet/create?description=Lorem%20Ipsum');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'hourlyRate' => 100,
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->findAll()[0];
        self::assertEquals('Lorem Ipsum', $timesheet->getDescription());
    }

    public function testCreateActionWithDescriptionHtmlInjection(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $this->request($client, '/timesheet/create?description=Some text"><bold>HelloWorld<%2Fbold>');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'hourlyRate' => 100,
                'project' => 1,
                'activity' => 1,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->findAll()[0];
        self::assertEquals('Some text"><bold>HelloWorld</bold>', $timesheet->getDescription());
    }

    public function testEditAction(): void
    {
        $client = $this->getClientForAuthenticatedUser();

        $this->setSystemConfiguration('timesheet.rules.long_running_duration', '1440');

        $fixture = new TimesheetFixtures();
        $fixture->setAmount(1);
        $fixture->setUser($this->getUserByRole(User::ROLE_USER));
        $fixture->setFixedStartDate(new \DateTime('-2 hours'));
        $timesheets = $this->importFixture($fixture);
        $id = $timesheets[0]->getId();

        $fixture = new TagFixtures();
        $fixture->importAmount(TagsType::MAX_AMOUNT_SELECT);
        $this->importFixture($fixture);

        $this->request($client, '/timesheet/' . $id . '/edit');

        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());

        self::assertStringContainsString(
            'href="https://www.kimai.org/documentation/timesheet.html',
            $response->getContent(),
            'Could not find link to documentation'
        );

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'description' => 'foo-bar',
                'tags' => 'foo,bar, testing, hello world,,',
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());
        $this->assertHasFlashSaveSuccess($client);

        $em = $this->getEntityManager();
        /** @var Timesheet $timesheet */
        $timesheet = $em->getRepository(Timesheet::class)->find($id);
        self::assertEquals('foo-bar', $timesheet->getDescription());
    }

    public function testMultiDeleteAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $user = $this->getUserByRole(User::ROLE_USER);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(10);
        $fixture->setUser($user);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $node = $form->getFormNode();
        $node->setAttribute('action', $this->createUrl('/timesheet/multi-delete'));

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
        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();

        $em->clear();
        self::assertEquals(0, $em->getRepository(Timesheet::class)->count([]));
    }

    public function testMultiUpdate(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(10);
        $fixture->setUser($user);
        $this->importFixture($fixture);

        $fixture = new TagFixtures();
        $fixture->importAmount(TagsType::MAX_AMOUNT_SELECT);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $node = $form->getFormNode();
        $node->setAttribute('action', $this->createUrl('/timesheet/multi-update'));

        $em = $this->getEntityManager();
        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(10, $timesheets);
        $ids = [];
        foreach ($timesheets as $timesheet) {
            self::assertEmpty($timesheet->getTags());
            self::assertFalse($timesheet->isExported());
            $ids[] = $timesheet->getId();
        }
        // FIXME
        $client->submit($form, [
            'multi_update_table' => [
                'entities' => implode(',', $ids)
            ]
        ]);
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        $client->submit($form, [
            'timesheet_multi_update' => [
                'exported' => true,
                'tags' => 'test, foo-bar',
                'fixedRate' => 13,
            ]
        ]);

        $em->clear();

        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(10, $timesheets);
        foreach ($timesheets as $timesheet) {
            self::assertCount(2, $timesheet->getTags());
            self::assertTrue($timesheet->isExported());
            self::assertEquals(13, $timesheet->getFixedRate());
        }
    }

    /**
     * Creates 5 stopped timesheets with a duration of 4 hours and opens the multi-update form for them.
     */
    private function openMultiUpdateWithFourHourTimesheets(HttpKernelBrowser $client): void
    {
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $fixture = new TimesheetFixtures();
        $fixture->setAmount(5);
        $fixture->setAmountRunning(0);
        $fixture->setUser($user);
        $fixture->setCallback(function (Timesheet $timesheet): void {
            $begin = $timesheet->getBegin();
            self::assertNotNull($begin);
            $begin = clone $begin;
            $begin->setTime(8, 0, 0);
            $timesheet->setBegin($begin);
            $end = clone $begin;
            $end->modify('+ 4 hours');
            $timesheet->setEnd($end);
            $timesheet->setBreak(0);
            $timesheet->setDuration(14400);
        });
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $node = $form->getFormNode();
        $node->setAttribute('action', $this->createUrl('/timesheet/multi-update'));

        $ids = [];
        foreach ($this->getEntityManager()->getRepository(Timesheet::class)->findAll() as $timesheet) {
            $ids[] = $timesheet->getId();
        }
        self::assertCount(5, $ids);

        $client->submit($form, [
            'multi_update_table' => [
                'entities' => implode(',', $ids)
            ]
        ]);
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testMultiUpdateWithoutBreakTime(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->setSystemConfiguration('timesheet.rules.break_time_active', false);

        $this->openMultiUpdateWithFourHourTimesheets($client);

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]');
        self::assertEquals(0, $form->filter('input[name="timesheet_multi_update[break]"]')->count());
    }

    public function testMultiUpdateWithBreakTime(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->setSystemConfiguration('timesheet.rules.break_time_active', true);

        $this->openMultiUpdateWithFourHourTimesheets($client);

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        $client->submit($form, [
            'timesheet_multi_update' => [
                'break' => '0:30',
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
        $client->followRedirect();
        $this->assertHasFlashSaveSuccess($client);

        $em = $this->getEntityManager();
        $em->clear();

        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(5, $timesheets);
        foreach ($timesheets as $timesheet) {
            self::assertEquals(1800, $timesheet->getBreak());
            self::assertEquals(12600, $timesheet->getDuration());
        }
    }

    public function testMultiUpdateWithBreakTimeLongerThanDuration(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->setSystemConfiguration('timesheet.rules.break_time_active', true);

        $this->openMultiUpdateWithFourHourTimesheets($client);

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        $client->submit($form, [
            'timesheet_multi_update' => [
                'break' => '5:00',
            ]
        ]);
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertStringContainsString('Duration cannot be negative.', (string) $client->getResponse()->getContent());

        $em = $this->getEntityManager();
        $em->clear();

        /** @var Timesheet[] $timesheets */
        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        self::assertCount(5, $timesheets);
        foreach ($timesheets as $timesheet) {
            self::assertEquals(0, $timesheet->getBreak());
            self::assertEquals(14400, $timesheet->getDuration());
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

        $this->request($client, '/timesheet/' . $newId . '/duplicate');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, $form->getPhpValues());

        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));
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
     * @return array{0: Project, 1: Activity, 2: Timesheet}
     */
    private function createLockedProjectWithTimesheet(User $user, ?string $lockedUntil, string $begin, ?string $end, string $suffix = ''): array
    {
        $em = $this->getEntityManager();

        $customer = new Customer('locked customer' . $suffix);
        $customer->setCountry('DE');
        $customer->setCurrency('EUR');
        $customer->setTimezone('Europe/London');
        $em->persist($customer);

        $project = new Project();
        $project->setName('locked project' . $suffix);
        $project->setCustomer($customer);
        if ($lockedUntil !== null) {
            $project->setLockedUntil(new \DateTimeImmutable($lockedUntil));
        }
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('locked activity' . $suffix);
        $activity->setProject($project);
        $em->persist($activity);
        $em->flush();

        $timesheet = new Timesheet();
        $timesheet->setUser($user);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);
        $timesheet->setBegin(new \DateTime($begin));
        $timesheet->setDescription('LOCKED_RECORD');
        if ($end !== null) {
            $timesheet->setEnd(new \DateTime($end));
        }
        $em->persist($timesheet);
        $em->flush();

        return [$project, $activity, $timesheet];
    }

    public function testEditActionIsDeniedForLockedProjectPeriod(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        [, , $timesheet] = $this->createLockedProjectWithTimesheet($user, '-1 month', '-2 months', '-2 months +1 hour');

        $this->request($client, '/timesheet/' . $timesheet->getId() . '/edit');
        $this->assertAccessDenied($client);
    }

    public function testDuplicateActionIsDeniedForLockedProjectPeriod(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        [, , $timesheet] = $this->createLockedProjectWithTimesheet($user, '-1 month', '-2 months', '-2 months +1 hour');

        $this->request($client, '/timesheet/' . $timesheet->getId() . '/duplicate');
        $this->assertAccessDenied($client);
    }

    public function testEditActionIsAllowedAfterLockedProjectPeriod(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        // the record starts after the lock date and is therefore not affected
        [, , $timesheet] = $this->createLockedProjectWithTimesheet($user, '-1 month', '-2 hours', '-1 hour');

        $this->request($client, '/timesheet/' . $timesheet->getId() . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testMultiDeleteSkipsLockedProjectPeriod(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        [, , $locked] = $this->createLockedProjectWithTimesheet($user, '-1 month', '-2 months', '-2 months +1 hour', ' locked');
        [, , $unlocked] = $this->createLockedProjectWithTimesheet($user, null, '-2 months', '-2 months +1 hour', ' open');

        $this->assertAccessIsGranted($client, '/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $node = $form->getFormNode();
        $node->setAttribute('action', $this->createUrl('/timesheet/multi-delete'));

        $em = $this->getEntityManager();
        $ids = [];
        foreach ($em->getRepository(Timesheet::class)->findAll() as $timesheet) {
            $ids[] = $timesheet->getId();
        }
        self::assertCount(2, $ids);

        $client->submit($form, [
            'multi_update_table' => [
                'entities' => implode(',', $ids)
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));

        $em->clear();
        // the locked record survived, the other one was deleted
        self::assertEquals(1, $em->getRepository(Timesheet::class)->count([]));
        self::assertInstanceOf(Timesheet::class, $em->getRepository(Timesheet::class)->find($locked->getId()));
        self::assertNull($em->getRepository(Timesheet::class)->find($unlocked->getId()));
    }

    public function testMultiUpdateCannotMoveRecordsIntoLockedProjectPeriod(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        // the record itself is not locked, but the project it should be moved to is
        [, , $open] = $this->createLockedProjectWithTimesheet($user, null, '-2 months', '-2 months +1 hour', ' open');
        [$locked, $lockedActivity] = $this->createLockedProjectWithTimesheet($user, '-1 month', '-2 hours', '-1 hour', ' locked');

        $this->assertAccessIsGranted($client, '/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $form->getFormNode()->setAttribute('action', $this->createUrl('/timesheet/multi-update'));
        $client->submit($form, [
            'multi_update_table' => [
                'entities' => (string) $open->getId()
            ]
        ]);
        self::assertTrue($client->getResponse()->isSuccessful());

        // the project and activity choices are rendered dynamically, so the values are posted directly
        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        $values = $form->getPhpValues();
        $values['timesheet_multi_update']['project'] = $locked->getId();
        $values['timesheet_multi_update']['activity'] = $lockedActivity->getId();
        $this->request($client, '/timesheet/multi-update', 'POST', $values);

        // the batch update is rejected as a whole and the form is shown again with the error
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertStringContainsString('The project is locked for the selected times.', (string) $client->getResponse()->getContent());

        $em = $this->getEntityManager();
        $em->clear();
        $reloaded = $em->getRepository(Timesheet::class)->find($open->getId());
        self::assertInstanceOf(Timesheet::class, $reloaded);
        self::assertNotEquals($locked->getId(), $reloaded->getProject()?->getId(), 'A record was bulk-moved into a locked project period.');
    }

    public function testMultiUpdateStillMovesRecordsToUnlockedProjects(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        [, , $record] = $this->createLockedProjectWithTimesheet($user, null, '-2 hours', '-1 hour', ' source');
        // the target project has a lock, but it ends before the date of the record
        [$target, $targetActivity] = $this->createLockedProjectWithTimesheet($user, '-1 month', '-2 hours', '-1 hour', ' target');

        $this->assertAccessIsGranted($client, '/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $form->getFormNode()->setAttribute('action', $this->createUrl('/timesheet/multi-update'));
        $client->submit($form, [
            'multi_update_table' => [
                'entities' => (string) $record->getId()
            ]
        ]);
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        $values = $form->getPhpValues();
        $values['timesheet_multi_update']['project'] = $target->getId();
        $values['timesheet_multi_update']['activity'] = $targetActivity->getId();
        $this->request($client, '/timesheet/multi-update', 'POST', $values);

        $em = $this->getEntityManager();
        $em->clear();
        $reloaded = $em->getRepository(Timesheet::class)->find($record->getId());
        self::assertInstanceOf(Timesheet::class, $reloaded);
        self::assertEquals($target->getId(), $reloaded->getProject()?->getId());
    }

    public function testMultiUpdateCannotMoveRecordsIntoForeignTeamProject(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        $em = $this->getEntityManager();

        // the attacker is member of team A, which owns the source project
        [$own, , $timesheet] = $this->createLockedProjectWithTimesheet($user, null, '-2 hours', '-1 hour', ' own');
        $teamA = new Team('team A');
        $teamA->addUser($user);
        $teamA->addProject($own);
        $em->persist($teamA);

        // the target project belongs to team B, the attacker is not a member
        [$foreign] = $this->createLockedProjectWithTimesheet($this->getUserByRole(User::ROLE_ADMIN), null, '-2 hours', '-1 hour', ' foreign');
        $teamB = new Team('team B');
        $teamB->addProject($foreign);
        $em->persist($teamB);

        // a global activity, which is allowed on every project
        $global = new Activity();
        $global->setName('global activity');
        $em->persist($global);
        $em->flush();

        $this->assertAccessIsGranted($client, '/timesheet/');

        $form = $client->getCrawler()->filter('form[name=multi_update_table]')->form();
        $form->getFormNode()->setAttribute('action', $this->createUrl('/timesheet/multi-update'));
        $client->submit($form, [
            'multi_update_table' => [
                'entities' => (string) $timesheet->getId()
            ]
        ]);
        self::assertTrue($client->getResponse()->isSuccessful());

        // the foreign project is not rendered in the choice list, so the id is posted directly
        $form = $client->getCrawler()->filter('form[name=timesheet_multi_update]')->form();
        $values = $form->getPhpValues();
        $values['timesheet_multi_update']['project'] = $foreign->getId();
        $values['timesheet_multi_update']['activity'] = $global->getId();
        $this->request($client, '/timesheet/multi-update', 'POST', $values);

        $em->clear();
        $reloaded = $em->getRepository(Timesheet::class)->find($timesheet->getId());
        self::assertInstanceOf(Timesheet::class, $reloaded);
        self::assertEquals($own->getId(), $reloaded->getProject()?->getId(), 'A record was bulk-moved into a project of a foreign team.');
    }

    public function testTimesheetActionsAreHiddenForLockedProjectPeriod(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        [, , $timesheet] = $this->createLockedProjectWithTimesheet($user, '-1 month', '-2 months', '-2 months +1 hour');

        $this->assertAccessIsGranted($client, '/timesheet/');
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);

        self::assertStringNotContainsString('/timesheet/' . $timesheet->getId() . '/edit', $content);
        self::assertStringNotContainsString('/timesheet/' . $timesheet->getId() . '/duplicate', $content);
        self::assertStringNotContainsString('/timesheet/' . $timesheet->getId() . '/delete', $content);
    }

    /**
     * Creates a customer, project and activity which are restricted to a team the given user is not a member of,
     * plus a global activity which is restricted to that foreign team.
     *
     * @return array{customer: Customer, project: Project, activity: Activity, global: Activity}
     */
    private function createForeignTeamEntities(User $user): array
    {
        $em = $this->getEntityManager();

        $ownTeam = new Team('toolbar own team');
        $ownTeam->addUser($user);
        $em->persist($ownTeam);

        $foreignTeam = new Team('toolbar foreign team');
        $em->persist($foreignTeam);

        $customer = new Customer('GHSA toolbar secret customer');
        $customer->setCountry('DE');
        $customer->setCurrency('EUR');
        $customer->setTimezone('Europe/Berlin');
        $foreignTeam->addCustomer($customer);
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA toolbar secret project');
        $project->setCustomer($customer);
        $foreignTeam->addProject($project);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('GHSA toolbar secret activity');
        $activity->setProject($project);
        $foreignTeam->addActivity($activity);
        $em->persist($activity);

        $global = new Activity();
        $global->setName('GHSA toolbar secret global activity');
        $foreignTeam->addActivity($global);
        $em->persist($global);

        $em->flush();

        return ['customer' => $customer, 'project' => $project, 'activity' => $activity, 'global' => $global];
    }

    /**
     * Submitted filter IDs were OR-ed with the team permission criteria of the toolbar selects,
     * which rendered the names of team-restricted projects, customers and activities as selected options.
     */
    public function testToolbarDoesNotDiscloseForeignTeamProjectAndActivity(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $entities = $this->createForeignTeamEntities($this->getUserByRole(User::ROLE_USER));

        $this->assertAccessIsGranted($client, '/timesheet/?projects[]=' . $entities['project']->getId() . '&activities[]=' . $entities['activity']->getId());
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);

        self::assertStringNotContainsString('GHSA toolbar secret customer', $content, 'Name of a foreign team customer was disclosed');
        self::assertStringNotContainsString('GHSA toolbar secret project', $content, 'Name of a foreign team project was disclosed');
        self::assertStringNotContainsString('GHSA toolbar secret activity', $content, 'Name of a foreign team activity was disclosed');
    }

    public function testToolbarDoesNotDiscloseForeignTeamCustomer(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $entities = $this->createForeignTeamEntities($this->getUserByRole(User::ROLE_USER));

        $this->assertAccessIsGranted($client, '/timesheet/?customers[]=' . $entities['customer']->getId());
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);

        self::assertStringNotContainsString('GHSA toolbar secret customer', $content, 'Name of a foreign team customer was disclosed');
    }

    /**
     * The activity select of the toolbar never received the current user, so no team criteria were applied at all.
     */
    public function testToolbarDoesNotOfferGlobalActivityOfForeignTeam(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->createForeignTeamEntities($this->getUserByRole(User::ROLE_USER));

        $this->assertAccessIsGranted($client, '/timesheet/');
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);

        self::assertStringNotContainsString('GHSA toolbar secret global activity', $content, 'A global activity of a foreign team is offered');
    }

    /**
     * Hidden entities are not a security barrier: records using an ended and hidden project
     * of the users own team must stay editable after limiting the "include" option by permissions.
     */
    public function testEditActionWithHiddenProjectAndActivityOfOwnTeam(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $user = $this->getUserByRole(User::ROLE_USER);
        $em = $this->getEntityManager();

        $ownTeam = new Team('hidden entities own team');
        $ownTeam->addUser($user);
        $em->persist($ownTeam);

        $customer = new Customer('hidden entities customer');
        $customer->setCountry('DE');
        $customer->setCurrency('EUR');
        $customer->setTimezone('Europe/Berlin');
        $customer->setVisible(false);
        $ownTeam->addCustomer($customer);
        $em->persist($customer);

        $project = new Project();
        $project->setName('hidden entities project');
        $project->setCustomer($customer);
        $project->setStart(new \DateTime('2025-01-01 00:00:00'));
        $project->setEnd(new \DateTime('2025-01-31 23:59:59'));
        $project->setVisible(false);
        $ownTeam->addProject($project);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('hidden entities activity');
        $activity->setProject($project);
        $activity->setVisible(false);
        $ownTeam->addActivity($activity);
        $em->persist($activity);

        $timesheet = new Timesheet();
        $timesheet->setUser($user);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);
        $timesheet->setBegin(new \DateTime('2025-01-10 10:00:00'));
        $timesheet->setEnd(new \DateTime('2025-01-10 12:00:00'));
        $em->persist($timesheet);
        $em->flush();

        $this->assertAccessIsGranted($client, '/timesheet/' . $timesheet->getId() . '/edit');
        $crawler = $client->getCrawler();
        self::assertCount(1, $crawler->filter('#timesheet_edit_form_project option[value="' . $project->getId() . '"][selected]'), 'Hidden project is not selectable');
        self::assertCount(1, $crawler->filter('#timesheet_edit_form_activity option[value="' . $activity->getId() . '"][selected]'), 'Hidden activity is not selectable');

        $form = $crawler->filter('form[name=timesheet_edit_form]')->form();
        $client->submit($form, [
            'timesheet_edit_form' => [
                'description' => 'edited hidden entities',
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/timesheet/'));

        $em->clear();
        $reloaded = $em->getRepository(Timesheet::class)->find($timesheet->getId());
        self::assertInstanceOf(Timesheet::class, $reloaded);
        self::assertEquals('edited hidden entities', $reloaded->getDescription());
        self::assertEquals($project->getId(), $reloaded->getProject()?->getId());
        self::assertEquals($activity->getId(), $reloaded->getActivity()?->getId());
    }
}
