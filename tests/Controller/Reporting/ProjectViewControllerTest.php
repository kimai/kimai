<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Reporting;

use App\Entity\User;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use App\Tests\DataFixtures\ActivityFixtures;
use App\Tests\DataFixtures\CustomerFixtures;
use App\Tests\DataFixtures\ProjectFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[Group('integration')]
class ProjectViewControllerTest extends AbstractControllerBaseTestCase
{
    public function testReportIsSecure(): void
    {
        $this->assertUrlIsSecured('/reporting/project_view');
    }

    public function testReportExportIsSecure(): void
    {
        $this->assertUrlIsSecured('/reporting/project_view/export');
    }

    /**
     * The export route shares its dataset with the report and must therefore be
     * protected by the same permissions, see GHSA-pvc4-crg3-gj44.
     */
    public function testReportExportIsSecureForRole(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/reporting/project_view/export');
    }

    public function testReportIsSecureForRole(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/reporting/project_view');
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
        $projects->setAmount(2);
        $projects->setIsVisible(true);
        $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setAmount(5);
        $activities->setIsGlobal(true);
        $activities = $this->importFixture($activities);

        $timesheets = new TimesheetFixtures();
        $timesheets->setAmount(50);
        $timesheets->setActivities($activities);
        $timesheets->setUser($this->getUserByRole(User::ROLE_TEAMLEAD));
        $this->importFixture($timesheets);

        $this->assertAccessIsGranted($client, '/reporting/project_view');
        self::assertStringContainsString('<div class="card-body project_view_reporting-box', $client->getResponse()->getContent());
        $rows = $client->getCrawler()->filterXPath("//table[contains(@class, 'dataTable')]/tbody/tr[not(@class='summary')]");
        self::assertGreaterThan(0, $rows->count());
    }

    public function testReportExport(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $customers = new CustomerFixtures();
        $customers->setIsVisible(true);
        $customers->setAmount(1);
        $customers = $this->importFixture($customers);

        $projects = new ProjectFixtures();
        $projects->setCustomers($customers);
        $projects->setAmount(2);
        $projects->setIsVisible(true);
        $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setAmount(5);
        $activities->setIsGlobal(true);
        $activities = $this->importFixture($activities);

        $timesheets = new TimesheetFixtures();
        $timesheets->setAmount(50);
        $timesheets->setActivities($activities);
        $timesheets->setUser($this->getUserByRole(User::ROLE_TEAMLEAD));
        $this->importFixture($timesheets);

        $this->assertAccessIsGranted($client, '/reporting/project_view/export');
        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertNotNull($response->headers->get('Content-Type'));
        self::assertEquals('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        self::assertNotNull($response->headers->get('Content-Disposition'));
        self::assertStringContainsString('attachment; filename=kimai-export-project-overview_', $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));
    }

    /**
     * The export must hide the same columns as the report.
     *
     * @param array<string> $permissions
     * @param array<string> $visible
     * @param array<string> $hidden
     */
    #[DataProvider('getExportColumnData')]
    public function testReportExportColumnsDependOnPermissions(string $roleName, array $permissions, array $visible, array $hidden): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->grantPermissions(User::ROLE_USER, $roleName, array_merge(['project_reporting', 'budget_project', 'time_project'], $permissions));

        $this->assertAccessIsGranted($client, '/reporting/project_view/export?includeNoWork=1');
        $columns = explode("\n", $this->getExcelExportContent($client));

        foreach ($visible as $column) {
            self::assertContains($column, $columns);
        }
        foreach ($hidden as $column) {
            self::assertNotContains($column, $columns);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string>, 2: array<string>, 3: array<string>}>
     */
    public static function getExportColumnData(): iterable
    {
        yield 'no permission' => ['TEST_PROJECT_VIEW_NONE', [], ['Duration'], ['Not exported', 'Not billed']];
        yield 'export only' => ['TEST_PROJECT_VIEW_EXPORT', ['create_export'], ['Not exported'], ['Not billed']];
        yield 'invoice only' => ['TEST_PROJECT_VIEW_INVOICE', ['view_invoice'], ['Not billed'], ['Not exported']];
        yield 'both' => ['TEST_PROJECT_VIEW_BOTH', ['create_export', 'view_invoice'], ['Not exported', 'Not billed'], []];
    }
}
