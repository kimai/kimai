<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Reporting\ProjectDateRange;

use App\Entity\Customer;
use App\Entity\Project;
use App\Model\ProjectBudgetStatisticModel;
use App\Model\Statistic\BudgetStatistic;
use App\Reporting\ProjectDateRange\ProjectDateRangeExporter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-import-type CustomerProjects from ProjectDateRangeExporter
 */
#[CoversClass(ProjectDateRangeExporter::class)]
class ProjectDateRangeExporterTest extends TestCase
{
    private function createExporter(): ProjectDateRangeExporter
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new ProjectDateRangeExporter($translator);
    }

    private function loadSheet(\SplFileInfo $file): Worksheet
    {
        self::assertFileExists($file->getPathname());

        $spreadsheet = IOFactory::load($file->getPathname());
        unlink($file->getPathname());

        return $spreadsheet->getActiveSheet();
    }

    private function createProject(Customer $customer, string $name, int $duration, float $revenue, float $costs): ProjectBudgetStatisticModel
    {
        $project = new Project();
        $project->setName($name);
        $project->setCustomer($customer);

        $statistic = new BudgetStatistic();
        $statistic->setDuration($duration);
        $statistic->setRateBillable($revenue);
        $statistic->setInternalRate($costs);

        $model = new ProjectBudgetStatisticModel($project);
        $model->setStatistic($statistic);

        return $model;
    }

    /**
     * @return array<int, CustomerProjects>
     */
    private function getEntries(string $currencyB = 'EUR'): array
    {
        $customerA = new Customer('Customer A');
        $customerA->setCurrency('EUR');
        $customerB = new Customer('Customer B');
        $customerB->setCurrency($currencyB);

        // intentionally unsorted, the export sorts customers and projects by name
        return [
            2 => [
                'customer' => $customerB,
                'projects' => [
                    $this->createProject($customerB, 'Project B1', 1800, 50.5, 20.0),
                ],
            ],
            1 => [
                'customer' => $customerA,
                'projects' => [
                    $this->createProject($customerA, 'Project A2', 3600, 100.0, 40.25),
                    $this->createProject($customerA, 'Project A1', 5400, 12.34, 2.0),
                ],
            ],
        ];
    }

    public function testExportProjects(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export($this->getEntries(), false, true));

        self::assertEquals('F', $sheet->getHighestColumn());
        self::assertEquals(['customer', 'project', 'duration', 'revenue', 'costs', 'profit'], $sheet->rangeToArray('A1:F1')[0]);

        // sorted by customer and project name, customer is repeated in every row
        self::assertEquals(['Customer A', 'Project A1', '01:30', 12.34, 2, 10.34], $this->getRow($sheet, 2));
        self::assertEquals(['Customer A', 'Project A2', '01:00', 100, 40.25, 59.75], $this->getRow($sheet, 3));
        self::assertEquals(['Customer B', 'Project B1', '00:30', 50.5, 20, 30.5], $this->getRow($sheet, 4));
        self::assertEquals(['sum.total', null, '03:00', 162.84, 62.25, 100.59], $this->getRow($sheet, 5));
        self::assertEquals(5, $sheet->getHighestDataRow());

        // durations are real Excel times, money values are numbers with the customer currency
        self::assertSame(0.0625, $sheet->getCell('C2')->getValue());
        self::assertEquals('[hh]:mm', $sheet->getStyle('C2')->getNumberFormat()->getFormatCode());
        self::assertEquals('#,##0.00 "EUR"', $sheet->getStyle('D2')->getNumberFormat()->getFormatCode());
        self::assertEquals('#,##0.00 "EUR"', $sheet->getStyle('F5')->getNumberFormat()->getFormatCode());

        // totals row
        self::assertTrue($sheet->getStyle('A5')->getFont()->getBold());
        self::assertEquals(Border::BORDER_THIN, $sheet->getStyle('B5')->getBorders()->getTop()->getBorderStyle());
        self::assertFalse($sheet->getStyle('A4')->getFont()->getBold());

        // quick filter covers header and data, but not the totals row
        self::assertEquals('A1:F4', $sheet->getAutoFilter()->getRange());
    }

    public function testExportGroupedByCustomer(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export($this->getEntries('USD'), true, true));

        self::assertEquals('E', $sheet->getHighestColumn());
        self::assertEquals(['customer', 'duration', 'revenue', 'costs', 'profit'], $sheet->rangeToArray('A1:E1')[0]);

        self::assertEquals(['Customer A', '02:30', 112.34, 42.25, 70.09], $this->getRow($sheet, 2, 'E'));
        self::assertEquals(['Customer B', '00:30', 50.5, 20, 30.5], $this->getRow($sheet, 3, 'E'));
        self::assertEquals(['sum.total', '03:00', 162.84, 62.25, 100.59], $this->getRow($sheet, 4, 'E'));
        self::assertEquals(4, $sheet->getHighestDataRow());

        self::assertEquals('#,##0.00 "EUR"', $sheet->getStyle('C2')->getNumberFormat()->getFormatCode());
        self::assertEquals('#,##0.00 "USD"', $sheet->getStyle('C3')->getNumberFormat()->getFormatCode());
        // mixed currencies: the totals have no currency
        self::assertEquals('#,##0.00', $sheet->getStyle('C4')->getNumberFormat()->getFormatCode());

        self::assertEquals('A1:E3', $sheet->getAutoFilter()->getRange());
    }

    public function testExportWithoutRates(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export($this->getEntries(), false, false));

        self::assertEquals('C', $sheet->getHighestColumn());
        self::assertEquals(['customer', 'project', 'duration'], $sheet->rangeToArray('A1:C1')[0]);
        self::assertEquals(['Customer A', 'Project A1', '01:30'], $this->getRow($sheet, 2, 'C'));
        self::assertEquals(['sum.total', null, '03:00'], $this->getRow($sheet, 5, 'C'));
    }

    public function testExportGroupedByCustomerWithoutRates(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export($this->getEntries(), true, false));

        self::assertEquals('B', $sheet->getHighestColumn());
        self::assertEquals(['customer', 'duration'], $sheet->rangeToArray('A1:B1')[0]);
        self::assertEquals(['Customer B', '00:30'], $this->getRow($sheet, 3, 'B'));
        self::assertEquals(['sum.total', '03:00'], $this->getRow($sheet, 4, 'B'));
    }

    public function testExportWithoutData(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export([], false, true));

        self::assertEquals(['customer', 'project', 'duration', 'revenue', 'costs', 'profit'], $sheet->rangeToArray('A1:F1')[0]);
        self::assertEquals(['sum.total', null, '00:00', 0, 0, 0], $this->getRow($sheet, 2));
        self::assertEquals(2, $sheet->getHighestDataRow());
    }

    /**
     * Returns the duration as displayed in Excel, all other values raw.
     *
     * @return array<mixed>
     */
    private function getRow(Worksheet $sheet, int $row, string $lastColumn = 'F'): array
    {
        $values = [];
        foreach ($sheet->rangeToArray('A' . $row . ':' . $lastColumn . $row, null, false, false, true)[$row] as $column => $value) {
            $isDuration = $sheet->getStyle($column . $row)->getNumberFormat()->getFormatCode() === '[hh]:mm';
            $values[] = $isDuration ? $sheet->getCell($column . $row)->getFormattedValue() : $value;
        }

        return $values;
    }
}
