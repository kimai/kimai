<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Reporting\CustomerMonthlyProjects;

use App\Reporting\CustomerMonthlyProjects\CustomerMonthlyProjectsExporter;
use App\Reporting\CustomerMonthlyProjects\CustomerMonthlyProjectsRepository;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-import-type ReportStats from CustomerMonthlyProjectsRepository
 */
#[CoversClass(CustomerMonthlyProjectsExporter::class)]
class CustomerMonthlyProjectsExporterTest extends TestCase
{
    private function createExporter(): CustomerMonthlyProjectsExporter
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new CustomerMonthlyProjectsExporter($translator);
    }

    private function loadSheet(\SplFileInfo $file): Worksheet
    {
        self::assertFileExists($file->getPathname());

        $spreadsheet = IOFactory::load($file->getPathname());
        unlink($file->getPathname());

        return $spreadsheet->getActiveSheet();
    }

    /**
     * @return ReportStats
     */
    private function getStats(): array
    {
        $user = fn (int $id, string $name, int $duration, float $rate, float $internalRate) => [
            'id' => $id,
            'name' => $name,
            'duration' => $duration,
            'rate' => $rate,
            'internalRate' => $internalRate,
        ];

        return [
            // intentionally not sorted by customer, the export sorts them
            'stats' => [
                20 => [
                    'id' => 20,
                    'customer' => 'Customer B',
                    'customer_id' => 2,
                    'name' => 'Project B',
                    'activities' => [
                        5 => [
                            'id' => 5,
                            'name' => 'Activity 5',
                            'users' => [
                                3 => $user(3, 'User 3', 1800, 10.0, 5.0),
                            ],
                            'duration' => 1800,
                            'rate' => 10.0,
                            'internalRate' => 5.0,
                        ],
                    ],
                    'duration' => 1800,
                    'rate' => 10.0,
                    'internalRate' => 5.0,
                    'max_users' => 1,
                ],
                10 => [
                    'id' => 10,
                    'customer' => 'Customer A',
                    'customer_id' => 1,
                    'name' => 'Project A',
                    'activities' => [
                        5 => [
                            'id' => 5,
                            'name' => 'Activity 5',
                            'users' => [
                                1 => $user(1, 'User 1', 5400, 12.34, 6.5),
                                2 => $user(2, 'User 2', 3600, 100.01, 50.0),
                            ],
                            'duration' => 9000,
                            'rate' => 112.35,
                            'internalRate' => 56.5,
                        ],
                        7 => [
                            'id' => 7,
                            'name' => 'Activity 7',
                            'users' => [
                                2 => $user(2, 'User 2', 900, 0.99, 0.5),
                            ],
                            'duration' => 900,
                            'rate' => 0.99,
                            'internalRate' => 0.5,
                        ],
                    ],
                    'duration' => 9900,
                    'rate' => 113.34,
                    'internalRate' => 57.0,
                    'max_users' => 2,
                ],
            ],
            'projects' => [
                10 => ['id' => 10, 'name' => 'Project A', 'customer_id' => 1, 'customer' => 'Customer A', 'currency' => 'EUR'],
                20 => ['id' => 20, 'name' => 'Project B', 'customer_id' => 2, 'customer' => 'Customer B', 'currency' => 'USD'],
            ],
            'activities' => [
                5 => ['id' => 5, 'name' => 'Activity 5'],
                7 => ['id' => 7, 'name' => 'Activity 7'],
            ],
            'users' => [],
        ];
    }

    public function testExportDuration(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export($this->getStats(), 'duration'));

        // customer + project + 2 activities * 3 + total
        self::assertEquals('I', $sheet->getHighestColumn());

        // header
        self::assertEquals('customer', $sheet->getCell('A1')->getValue());
        self::assertEquals('project', $sheet->getCell('B1')->getValue());
        self::assertEquals('Activity 5', $sheet->getCell('C1')->getValue());
        self::assertEquals('Activity 7', $sheet->getCell('F1')->getValue());
        self::assertEquals('stats.durationTotal', $sheet->getCell('I1')->getValue());
        self::assertEquals('user', $sheet->getCell('C2')->getValue());
        self::assertEquals('stats.durationTotal', $sheet->getCell('D2')->getValue());
        self::assertEquals('sum.total', $sheet->getCell('E2')->getValue());
        self::assertEquals('user', $sheet->getCell('F2')->getValue());

        // customers are sorted, the customer name is only in the customer row
        self::assertEquals('Customer A', $sheet->getCell('A3')->getValue());
        self::assertNull($sheet->getCell('B3')->getValue());
        self::assertNull($sheet->getCell('I3')->getValue());
        self::assertNull($sheet->getCell('A4')->getValue());
        self::assertEquals('Project A', $sheet->getCell('B4')->getValue());
        self::assertEquals('User 1', $sheet->getCell('C4')->getValue());
        self::assertSame(1.5, $sheet->getCell('D4')->getValue());
        self::assertSame(2.5, $sheet->getCell('E4')->getValue());
        self::assertEquals('User 2', $sheet->getCell('F4')->getValue());
        self::assertSame(0.25, $sheet->getCell('G4')->getValue());
        self::assertSame(0.25, $sheet->getCell('H4')->getValue());
        self::assertSame(2.75, $sheet->getCell('I4')->getValue());
        self::assertNull($sheet->getCell('A5')->getValue());
        self::assertEquals('User 2', $sheet->getCell('C5')->getValue());
        self::assertSame(1, $sheet->getCell('D5')->getValue());
        self::assertNull($sheet->getCell('F5')->getValue());
        self::assertEquals('0.00', $sheet->getStyle('D4')->getNumberFormat()->getFormatCode());

        self::assertEquals('Customer B', $sheet->getCell('A6')->getValue());
        self::assertNull($sheet->getCell('A7')->getValue());
        self::assertEquals('Project B', $sheet->getCell('B7')->getValue());
        self::assertEquals('User 3', $sheet->getCell('C7')->getValue());
        self::assertSame(0.5, $sheet->getCell('D7')->getValue());
        self::assertNull($sheet->getCell('F7')->getValue());
        self::assertNull($sheet->getCell('H7')->getValue());
        self::assertSame(0.5, $sheet->getCell('I7')->getValue());
        self::assertEquals(7, $sheet->getHighestDataRow());

        // a line above every customer row, across the full width
        foreach (['A3', 'E3', 'I3', 'A6', 'I6'] as $cell) {
            self::assertEquals(Border::BORDER_THIN, $sheet->getStyle($cell)->getBorders()->getTop()->getBorderStyle(), $cell);
        }
        foreach (['A4', 'B4', 'I5', 'B7'] as $cell) {
            self::assertEquals(Border::BORDER_NONE, $sheet->getStyle($cell)->getBorders()->getTop()->getBorderStyle(), $cell);
        }

        // no quick filters
        self::assertEquals('', $sheet->getAutoFilter()->getRange());

        $merged = array_values($sheet->getMergeCells());
        sort($merged);
        self::assertEquals([
            'A1:A2', // customer header
            'B1:B2', // project header
            'B4:B5', // project A name
            'C1:E1', // activity 5 header
            'E4:E5', // project A - activity 5 total
            'F1:H1', // activity 7 header
            'H4:H5', // project A - activity 7 total
            'I1:I2', // total header
            'I4:I5', // project A total
        ], $merged);
    }

    public function testExportRate(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export($this->getStats(), 'rate'));

        self::assertEquals('stats.amountTotal', $sheet->getCell('I1')->getValue());
        self::assertSame(12.34, $sheet->getCell('D4')->getValue());
        self::assertSame(112.35, $sheet->getCell('E4')->getValue());
        self::assertSame(100.01, $sheet->getCell('D5')->getValue());
        self::assertSame(113.34, $sheet->getCell('I4')->getValue());
        self::assertEquals('#,##0.00 "EUR"', $sheet->getStyle('D4')->getNumberFormat()->getFormatCode());

        self::assertSame(10, $sheet->getCell('D7')->getValue());
        self::assertEquals('#,##0.00 "USD"', $sheet->getStyle('D7')->getNumberFormat()->getFormatCode());
    }

    public function testExportInternalRate(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export($this->getStats(), 'internalRate'));

        self::assertEquals('internalRate', $sheet->getCell('I1')->getValue());
        self::assertSame(6.5, $sheet->getCell('D4')->getValue());
        self::assertSame(57, $sheet->getCell('I4')->getValue());
        self::assertSame(5, $sheet->getCell('D7')->getValue());
    }

    public function testExportWithoutData(): void
    {
        $sut = $this->createExporter();
        $sheet = $this->loadSheet($sut->export(['stats' => [], 'projects' => [], 'activities' => [], 'users' => []], 'duration'));

        self::assertEquals('customer', $sheet->getCell('A1')->getValue());
        self::assertEquals('project', $sheet->getCell('B1')->getValue());
        self::assertEquals('stats.durationTotal', $sheet->getCell('C1')->getValue());
        // the second header row only holds activity sub-headers, so it stays empty
        self::assertEquals(1, $sheet->getHighestDataRow());
        // without activities there is nothing to filter
        self::assertEquals('', $sheet->getAutoFilter()->getRange());
    }
}
