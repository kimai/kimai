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
use App\Entity\ExportTemplate;
use App\Entity\Project;
use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Event\ExportItemsQueryEvent;
use App\Export\TooManyItemsExportException;
use App\Tests\DataFixtures\ExportTemplateFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\User\PermissionService;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

#[Group('integration')]
class ExportControllerTest extends AbstractControllerBaseTestCase
{
    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/export/');
    }

    public function testIsSecureForRole(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/export/');
    }

    public function testIndexActionHasErrorMessageOnEmptyQuery(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasNoEntriesWithFilter($client);
    }

    public function testIndexActionWithEntriesAndTeams(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $user = $this->getUserByRole(User::ROLE_USER);
        /** @var Team $team */
        $team = new Team('fooo');
        $team->addTeamlead($teamlead);
        $team->addUser($user);
        $em->persist($team);
        $em->persist($user);
        $em->persist($teamlead);
        $em->flush();

        $user = $this->getUserByRole(User::ROLE_USER);

        $begin = new \DateTime('first day of this month');
        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($user)
            ->setAmount(20)
            ->setStartDate($begin)
            ->setCallback(function (Timesheet $timesheet) use ($team, $em): void {
                $team->addProject($timesheet->getProject());
                $em->persist($team);
            })
        ;
        $this->importFixture($fixture);

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);

        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($teamlead)
            ->setAmount(2)
            ->setStartDate($begin)
        ;
        $this->importFixture($fixture);
        $em->flush();

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        // make sure all existing records are displayed
        $this->assertHasDataTable($client);
        // +1 row for summary
        $this->assertDataTableRowCount($client, 'datatable_export', 22);

        $header = $client->getCrawler()->filter('section.content div.datatable_export table.dataTable thead th');
        $titles = [];
        /** @var \DOMElement $th */
        foreach ($header as $th) {
            $titles[] = trim($th->textContent);
        }
        self::assertEquals([
            '', 'Date', 'From', 'To', 'User', 'Project', 'Activity', 'Description', 'Tags', 'Duration', 'Unit price', 'Internal price', 'Total price', '',
        ], $titles);

        // assert export type buttons are available
        $expected = [
            'csv' => 'csv',
            'print' => 'html',
            'pdf' => 'pdf',
            'xlsx' => 'xlsx'
        ];
        $node = $client->getCrawler()->filter('#export-buttons .startExportBtn');
        $this->assertGreaterThanOrEqual(\count($expected), $node->count());
        /** @var \DOMElement $button */
        foreach ($node->getIterator() as $button) {
            $type = $button->getAttribute('data-type');
            unset($expected[$type]);
        }
        self::assertEmpty($expected);
    }

    /**
     * The team form is only accessible with "edit_other_timesheet".
     */
    public function testIndexActionLinksToOwnEditFormWithoutEditOtherPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->grantPermissions(User::ROLE_USER, 'ROLE_EXPORT_VIEW', ['create_export', 'view_other_timesheet']);

        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($this->getUserByRole(User::ROLE_USER))
            ->setAmount(1)
            ->setStartDate(new \DateTime('first day of this month'))
        ;
        $timesheets = $this->importFixture($fixture);
        self::assertInstanceOf(Timesheet::class, $timesheets[0]);

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        $row = $client->getCrawler()->filter('div.datatable_export tr.open-edit');
        self::assertCount(1, $row);
        self::assertSame($this->createUrl('/timesheet/' . $timesheets[0]->getId() . '/edit'), $row->attr('data-href'));
    }

    public function testIndexActionWithEntriesForTeamleadDoesNotShowUserWithoutTeam(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $begin = new \DateTime('first day of this month');
        $user = $this->getUserByRole(User::ROLE_USER);

        // these should be ignored, becuase teamlead and user do NOT share a team!
        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($user)
            ->setAmount(20)
            ->setStartDate($begin)
        ;
        $this->importFixture($fixture);

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        // make sure existing records are not displayed
        $this->assertHasNoEntriesWithFilter($client);

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);

        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($teamlead)
            ->setAmount(2)
            ->setStartDate($begin)
        ;
        $this->importFixture($fixture);

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        // make sure all existing records are displayed
        $this->assertHasDataTable($client);
        // +1 row for summary
        $this->assertDataTableRowCount($client, 'datatable_export', 2);

        // assert export type buttons are available
        $expected = [
            'csv' => 'csv',
            'print' => 'html',
            'pdf' => 'pdf',
            'xlsx' => 'xlsx'
        ];
        $node = $client->getCrawler()->filter('#export-buttons .startExportBtn');
        $this->assertGreaterThanOrEqual(\count($expected), $node->count());
        /** @var \DOMElement $button */
        foreach ($node->getIterator() as $button) {
            $type = $button->getAttribute('data-type');
            unset($expected[$type]);
        }
        self::assertEmpty($expected);
    }

    public function testIndexActionHasSearchAsDefaultSubmitButton(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $this->request($client, '/export/');
        self::assertTrue($client->getResponse()->isSuccessful());

        // pressing enter in a filter field submits the form with its first submit button,
        // which has to run the search and must not save the filter as default
        $buttons = $client->getCrawler()->filter('form#export-form button[type="submit"]');
        self::assertGreaterThan(1, $buttons->count());
        self::assertEquals('performSearch', $buttons->first()->attr('name'));
    }

    private function importTimesheetsForCurrentMonth(int $amount): void
    {
        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($this->getUserByRole(User::ROLE_USER))
            ->setAmount($amount)
            ->setStartDate(new \DateTime('first day of this month'))
        ;
        $this->importFixture($fixture);
    }

    /**
     * Simulates a plugin that limits the amount of exported items.
     * @param positive-int $limit
     */
    private function limitExportItems(int $limit): void
    {
        $eventDispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $eventDispatcher);
        $eventDispatcher->addListener(ExportItemsQueryEvent::class, function (ExportItemsQueryEvent $event) use ($limit): void {
            $event->getExportQuery()->setMaxResults($limit);
        });
    }

    public function testIndexActionIsNotLimitedByDefault(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->importTimesheetsForCurrentMonth(5);

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        $crawler = $client->getCrawler();
        self::assertCount(0, $crawler->filter('div.alert-danger'));
        self::assertCount(1, $crawler->filter('#export-buttons'));
        // 5 rows + the summary footer
        self::assertCount(6, $crawler->filter('section.content table.dataTable tbody tr:not(.warning)'));
    }

    public function testIndexActionBelowLimitAllowsExport(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->importTimesheetsForCurrentMonth(5);
        $this->limitExportItems(5);

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        $crawler = $client->getCrawler();
        self::assertCount(0, $crawler->filter('div.alert-danger'));
        self::assertCount(1, $crawler->filter('#export-buttons'));
    }

    public function testIndexActionAboveLimitBlocksExportAndReportsRealCount(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->importTimesheetsForCurrentMonth(5);
        $this->limitExportItems(3);

        $this->request($client, '/export/?performSearch=performSearch');
        self::assertTrue($client->getResponse()->isSuccessful());

        $crawler = $client->getCrawler();
        self::assertCount(0, $crawler->filter('#export-buttons'));
        $callout = $crawler->filter('div.alert-danger')->text();
        // the statistic covers all matching items: the user has to know how far the search must be narrowed down
        self::assertStringContainsString('returns 5 results', $callout);
        self::assertStringContainsString('maximum of 3 entries', $callout);
        // the preview does not show more than the limit: 3 rows + the summary footer
        self::assertCount(4, $crawler->filter('section.content table.dataTable tbody tr:not(.warning)'));
    }

    public function testExportActionAboveLimitIsRejectedAndNothingIsMarkedAsExported(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        self::assertInstanceOf(KernelBrowser::class, $client);
        // the listener belongs to the booted kernel
        $client->disableReboot();
        $this->importTimesheetsForCurrentMonth(5);
        $this->limitExportItems(3);

        $this->request($client, '/export/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $client->catchExceptions(false);
        try {
            $this->submitExport($client, ['renderer' => 'print', 'markAsExported' => 1]);
            self::fail('Expected that the export is rejected');
        } catch (TooManyItemsExportException $ex) {
            self::assertStringContainsString('Limit reached! Found more than the allowed maximum of 3 items for export', $ex->getMessage());
        }

        $timesheets = $this->getEntityManager()->getRepository(Timesheet::class)->findAll();
        self::assertCount(5, $timesheets);
        foreach ($timesheets as $timesheet) {
            self::assertFalse($timesheet->isExported());
        }
    }

    public function testExportActionWithMissingRenderer(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $this->request($client, '/export/', 'GET');
        self::assertTrue($client->getResponse()->isSuccessful());

        $client->request('POST', $this->createUrl('/export/data'), ['_token' => $this->getExportToken($client)]);
        $this->assertRouteNotFound($client);
    }

    public function testExportActionRequiresValidToken(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $client->request('POST', $this->createUrl('/export/data'), ['renderer' => 'print', '_token' => 'not-a-valid-token']);

        $this->assertAccessDenied($client);
    }

    public function testExportActionWithInvalidFormData(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $this->request($client, '/export/', 'GET');
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->submitExport($client, ['renderer' => 'print', 'daterange' => 'sfsdfsdfsdf']);

        $this->assertAccessDenied($client);
    }

    public function testExportActionRequiresTokenToMarkAsExported(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $begin = new \DateTime('first day of this month');
        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($this->getUserByRole(User::ROLE_USER))
            ->setAmount(5)
            ->setStartDate($begin)
        ;
        $this->importFixture($fixture);

        // simulates a cross-site POST: no token, but all other fields are valid
        $client->request('POST', $this->createUrl('/export/data'), ['renderer' => 'print', 'markAsExported' => 1]);

        $this->assertAccessDenied($client);

        $timesheets = $this->getEntityManager()->getRepository(Timesheet::class)->findAll();
        self::assertCount(5, $timesheets);
        /** @var Timesheet $timesheet */
        foreach ($timesheets as $timesheet) {
            self::assertFalse($timesheet->isExported());
        }
    }

    private function getExportToken(HttpKernelBrowser $client): string
    {
        $token = $client->getCrawler()->filter('div#export-token')->attr('data-value');
        self::assertIsString($token);

        return $token;
    }

    /**
     * Simulates the javascript behind the export buttons: it takes the current state of the
     * toolbar form and posts it, together with the export only fields, to the export route.
     *
     * @param array<string, mixed> $params
     */
    private function submitExport(HttpKernelBrowser $client, array $params): void
    {
        $form = $client->getCrawler()->filter('#export-form')->form();
        $params = array_merge($form->getValues(), $params);
        $params['_token'] = $this->getExportToken($client);

        $client->request('POST', $this->createUrl('/export/data'), $params);
    }

    public function testExportActionWithInvalidRenderer(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $this->request($client, '/export/', 'GET');
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->submitExport($client, ['renderer' => 'default']);

        $this->assertRouteNotFound($client);
    }

    public function testExportAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        /** @var EntityManager $em */
        $em = $this->getEntityManager();

        $begin = new \DateTime('first day of this month');
        $fixture = new TimesheetFixtures();
        $fixture
            ->setUser($this->getUserByRole(User::ROLE_USER))
            ->setAmount(20)
            ->setStartDate($begin)
        ;
        $this->importFixture($fixture);

        $this->request($client, '/export/');
        self::assertTrue($client->getResponse()->isSuccessful());

        // don't add daterange to make sure the current month is the default range
        $this->submitExport($client, ['renderer' => 'print', 'markAsExported' => 1]);

        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());
        $content = $response->getContent();
        $node = $client->getCrawler()->filter('body');
        self::assertEquals(1, $node->count());

        // poor mans assertions ;-)
        /** @var \DOMElement $element */
        $element = $node->getIterator()[0];
        self::assertStringContainsString('export_print', $element->getAttribute('class'));
        self::assertStringContainsString('<h2 id="doc-title" contenteditable="true"', $content);
        self::assertStringContainsString('<h3 class="card-title" id="doc-summary" contenteditable="true" data-original="Summary">Summary</h3>', $content);

        $node = $client->getCrawler()->filter('section.export div#export-records table.dataTable tbody tr');
        // 20 rows + the summary footer
        self::assertEquals(21, $node->count());

        $timesheets = $em->getRepository(Timesheet::class)->findAll();
        /** @var Timesheet $timesheet */
        foreach ($timesheets as $timesheet) {
            self::assertTrue($timesheet->isExported());
        }
    }

    /**
     * Creates a project and an activity with budgets and one record for the teamlead.
     */
    private function createBudgetRecord(bool $withTeam): void
    {
        $em = $this->getEntityManager();
        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $teamlead->setPreferenceValue(UserPreference::INTERNAL_RATE, 77.25);

        $customer = new Customer('Globex');
        $customer->setCountry('DE');
        $customer->setCurrency('EUR');
        $customer->setTimezone('Europe/Berlin');

        $project = new Project();
        $project->setName('Globex Portal');
        $project->setCustomer($customer);
        $project->setBudget(9321.50);
        $project->setTimeBudget(360000);

        $activity = new Activity();
        $activity->setName('Globex Activity');
        $activity->setProject($project);
        $activity->setBudget(8321.50);
        $activity->setTimeBudget(180000);

        $em->persist($customer);
        $em->persist($project);
        $em->persist($activity);

        if ($withTeam) {
            $team = new Team('Globex Team');
            $team->addTeamlead($teamlead);
            $team->addProject($project);
            $em->persist($team);
        }

        $begin = new \DateTime('first day of this month 10:00:00');
        $timesheet = new Timesheet();
        $timesheet->setUser($teamlead);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);
        $timesheet->setBegin($begin);
        $timesheet->setEnd((clone $begin)->modify('+1 hour'));
        $timesheet->setDuration(3600);
        $timesheet->setRate(121.50);
        $timesheet->setHourlyRate(121.50);
        $em->persist($timesheet);
        $em->flush();
    }

    private function exportAsTeamlead(HttpKernelBrowser $client): string
    {
        $this->request($client, '/export/');
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->submitExport($client, ['renderer' => 'print']);
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString('Globex Portal', $content);

        return $content;
    }

    public function testPrintExportHidesBudgetsWithoutPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $this->createBudgetRecord(false);

        $content = $this->exportAsTeamlead($client);

        self::assertStringNotContainsString('€9,200.00', $content);
        self::assertStringNotContainsString('€8,200.00', $content);
        self::assertStringNotContainsString('99:00', $content);
        self::assertStringNotContainsString('49:00', $content);
        // teamleads can see rates by default
        self::assertStringContainsString('€121.50', $content);
        self::assertStringContainsString('€77.25', $content);
    }

    public function testPrintExportShowsBudgetsWithPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $this->createBudgetRecord(true);

        $content = $this->exportAsTeamlead($client);

        self::assertStringContainsString('€9,200.00', $content);
        self::assertStringContainsString('€8,200.00', $content);
        self::assertStringContainsString('99:00', $content);
        self::assertStringContainsString('49:00', $content);
    }

    public function testPrintExportHidesRatesWithoutPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $this->createBudgetRecord(false);

        $em = $this->getEntityManager();
        $role = (new Role())->setName(User::ROLE_TEAMLEAD);
        $em->persist($role);
        $em->flush();

        $permissionService = self::getContainer()->get(PermissionService::class);
        self::assertInstanceOf(PermissionService::class, $permissionService);
        foreach (['view_rate_own_timesheet', 'view_rate_other_timesheet'] as $permission) {
            $permissionService->saveRolePermission(
                (new RolePermission())->setRole($role)->setPermission($permission)->setAllowed(false)
            );
        }

        $content = $this->exportAsTeamlead($client);

        self::assertStringNotContainsString('121.50', $content);
        self::assertStringNotContainsString('77.25', $content);

        // the number of columns must be the same in all rows
        $crawler = $client->getCrawler();
        foreach (['column-hourlyRate', 'column-fixedRate', 'column-internalRate', 'column-rate', 'summary-internalRate', 'summary-rate'] as $class) {
            self::assertCount(0, $crawler->filter('.' . $class), $class);
        }
        $table = $crawler->filter('#export-records table');
        $columns = $table->filter('thead th')->count();
        foreach ($table->filter('tbody tr') as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            self::assertSame($columns, $row->getElementsByTagName('td')->length + $row->getElementsByTagName('th')->length);
        }
    }

    public function testCreateTemplateIsSecure(): void
    {
        $this->assertUrlIsSecured('/export/template-create');
    }

    public function testCreateTemplateIsSecureForRole(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/export/template-create');
    }

    public function testCreateTemplateIsSecureForTeamlead(): void
    {
        // GHSA-rw46-qg69-vg6h
        $this->assertUrlIsSecuredForRole(User::ROLE_TEAMLEAD, '/export/template-create');
    }

    public function testEditTemplateIsSecureForTeamlead(): void
    {
        // GHSA-rw46-qg69-vg6h
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        /** @var ExportTemplate[] $templates */
        $templates = $this->importFixture(new ExportTemplateFixtures());
        $id = $templates[0]->getId();

        $this->request($client, $this->createUrl('/export/template-edit/' . $id));
        $this->assertAccessDenied($client);
    }

    public function testCreateTemplateAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertAccessIsGranted($client, '/export/template-create');
        $form = $client->getCrawler()->filter('form[name=export_template_spreadsheet_form]')->form();
        $client->submit($form, [
            'export_template_spreadsheet_form' => [
                'title' => 'My temaplte name',
                'renderer' => 'xlsx',
                'language' => 'de',
                'columns' => 'date',
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/export/'));

        $templates = $this->getEntityManager()->getRepository(ExportTemplate::class)->findAll();
        self::assertCount(1, $templates);
        $template = array_pop($templates);
        $id = $template->getId();

        $this->request($client, $this->createUrl('/export/template-edit/' . $id));
        self::assertTrue($client->getResponse()->isSuccessful());
        $editForm = $client->getCrawler()->filter('form[name=export_template_spreadsheet_form]')->form();
        $field = $editForm->get('export_template_spreadsheet_form[title]');
        self::assertInstanceOf(FormField::class, $field);
        self::assertEquals('My temaplte name', $field->getValue());
    }

    public function testEditTemplateAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        /** @var ExportTemplate[] $templates */
        $templates = $this->importFixture(new ExportTemplateFixtures());

        $id = $templates[0]->getId();

        $this->request($client, $this->createUrl('/export/template-edit/' . $id));
        self::assertTrue($client->getResponse()->isSuccessful());
        $form = $client->getCrawler()->filter('form[name=export_template_spreadsheet_form]')->form();
        $field = $form->get('export_template_spreadsheet_form[title]');
        self::assertInstanceOf(FormField::class, $field);
        self::assertEquals('CSV Test', $field->getValue());

        $client->submit($form, [
            'export_template_spreadsheet_form' => [
                'title' => 'My temaplte name',
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/export/'));

        /** @var ExportTemplate $template */
        $template = $this->getEntityManager()->getRepository(ExportTemplate::class)->find($id);
        self::assertEquals('My temaplte name', $template->getTitle());
    }
}
