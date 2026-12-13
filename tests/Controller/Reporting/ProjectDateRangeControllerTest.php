<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Reporting;

use App\Entity\Project;
use App\Entity\User;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use App\Tests\DataFixtures\ActivityFixtures;
use App\Tests\DataFixtures\CustomerFixtures;
use App\Tests\DataFixtures\ProjectFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\Timesheet\DateTimeFactory;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

#[Group('integration')]
class ProjectDateRangeControllerTest extends AbstractControllerBaseTestCase
{
    public function testReportIsSecure(): void
    {
        $this->assertUrlIsSecured('/reporting/project_daterange');
    }

    public function testExportIsSecure(): void
    {
        $this->assertUrlIsSecured('/reporting/project_daterange/export');
    }

    private function prepareReport(): HttpKernelBrowser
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
        $projects->setCallback(function (Project $project): void {
            $project->setIsMonthlyBudget();
        });
        $this->importFixture($projects);

        $activities = new ActivityFixtures();
        $activities->setAmount(5);
        $activities->setIsGlobal(true);
        $activities = $this->importFixture($activities);

        $user = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $dateTimeFactory = DateTimeFactory::createByUser($user);
        $startMonth = $dateTimeFactory->getStartOfMonth();
        $startDate = $startMonth->add(new \DateInterval('P10D'));

        $timesheets = new TimesheetFixtures();
        $timesheets->setStartDate($startDate);
        $timesheets->setAmount(50);
        $timesheets->setActivities($activities);
        $timesheets->setUser($user);
        $this->importFixture($timesheets);

        return $client;
    }

    public function testReport(): void
    {
        $client = $this->prepareReport();

        $this->assertAccessIsGranted($client, '/reporting/project_daterange');
        self::assertStringContainsString('<div class="card-body project_daterange_reporting-box', $client->getResponse()->getContent());
        $rows = $client->getCrawler()->filterXPath("//table[contains(@class, 'dataTable')]/tbody/tr[not(@class='summary')]");
        self::assertGreaterThan(0, $rows->count());
    }

    private function assertExport(HttpKernelBrowser $client, string $url): Worksheet
    {
        $this->assertAccessIsGranted($client, $url);

        $response = $client->getResponse();
        self::assertTrue($response->isSuccessful());
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        // temporary file is removed after sending
        self::assertFileDoesNotExist($response->getFile());
        self::assertEquals('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        self::assertMatchesRegularExpression('/attachment; filename=kimai-export-projects_\d{4}-\d{2}\.xlsx/', (string) $response->headers->get('Content-Disposition'));

        $file = tempnam(sys_get_temp_dir(), 'kimai-test-xlsx');
        self::assertIsString($file);
        file_put_contents($file, $client->getInternalResponse()->getContent());
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        return $sheet;
    }

    public function testExport(): void
    {
        $client = $this->prepareReport();
        $sheet = $this->assertExport($client, '/reporting/project_daterange/export');

        self::assertEquals(['Customer', 'Project', 'Duration', 'Revenue', 'Costs', 'Profit'], $sheet->rangeToArray('A1:F1')[0]);
        // header + at least one project + totals
        $lastRow = $sheet->getHighestDataRow();
        self::assertGreaterThanOrEqual(3, $lastRow);
        self::assertNotEmpty($sheet->getCell('B2')->getValue());
        self::assertEquals('Total', $sheet->getCell('A' . $lastRow)->getValue());
    }

    public function testExportGroupedByCustomer(): void
    {
        $client = $this->prepareReport();
        $sheet = $this->assertExport($client, '/reporting/project_daterange/export?view=1');

        self::assertEquals(['Customer', 'Duration', 'Revenue', 'Costs', 'Profit'], $sheet->rangeToArray('A1:E1')[0]);
        self::assertEquals('E', $sheet->getHighestColumn());
        // header + one row per customer + totals
        $lastRow = $sheet->getHighestDataRow();
        self::assertGreaterThanOrEqual(3, $lastRow);
        $customers = [];
        for ($row = 2; $row < $lastRow; $row++) {
            $customers[] = $sheet->getCell('A' . $row)->getFormattedValue();
        }
        self::assertCount(\count(array_unique($customers)), $customers);
        self::assertEquals('Total', $sheet->getCell('A' . $lastRow)->getValue());
    }
}
