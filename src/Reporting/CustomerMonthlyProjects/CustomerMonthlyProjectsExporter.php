<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Reporting\CustomerMonthlyProjects;

use App\Constants;
use App\Utils\Duration;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderStyle;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Streams the "customer monthly projects" report into a XLSX file.
 *
 * Rows are written one by one, so memory usage does not grow with the size of the (sparse) report matrix.
 *
 * @phpstan-import-type ReportStats from CustomerMonthlyProjectsRepository
 */
final class CustomerMonthlyProjectsExporter
{
    private const DURATION_FORMAT = '0.00';
    private const COLUMN_WIDTH_CUSTOMER = 30;
    private const COLUMN_WIDTH_PROJECT = 30;
    private const COLUMN_WIDTH_USER = 20;
    private const COLUMN_WIDTH_VALUE = 12;
    /**
     * Zero-based index of the first activity column, the ones before are customer and project.
     */
    private const FIRST_ACTIVITY_COLUMN = 2;

    /**
     * @var array<string, Style>
     */
    private array $valueStyles = [];
    private readonly Duration $duration;

    public function __construct(private readonly TranslatorInterface $translator)
    {
        $this->duration = new Duration();
    }

    /**
     * @param ReportStats $stats
     * @param string $dataType one of: duration, rate, internalRate
     */
    public function export(array $stats, string $dataType): \SplFileInfo
    {
        $filename = @tempnam(sys_get_temp_dir(), 'kimai-export-xlsx');
        if (false === $filename) {
            throw new \Exception('Could not open temporary file');
        }

        $this->valueStyles = [];
        $activities = array_values($stats['activities']);
        $activityCount = \count($activities);
        // customer + project + (user, value, activity total) per activity + project total
        $lastColumn = self::FIRST_ACTIVITY_COLUMN + ($activityCount * 3);

        // column widths are one-based, all other column indexes are zero-based
        $options = new Options(properties: new Properties(creator: Constants::SOFTWARE));
        $options->setColumnWidth(self::COLUMN_WIDTH_CUSTOMER, 1);
        $options->setColumnWidth(self::COLUMN_WIDTH_PROJECT, 2);
        for ($i = 0; $i < $activityCount; $i++) {
            $userColumn = $this->getUserColumn($i) + 1;
            $options->setColumnWidth(self::COLUMN_WIDTH_USER, $userColumn);
            $options->setColumnWidthForRange(self::COLUMN_WIDTH_VALUE, $userColumn + 1, $userColumn + 2);
        }
        $options->setColumnWidth(self::COLUMN_WIDTH_VALUE, $lastColumn + 1);

        $writer = new Writer($options);
        $writer->openToFile($filename);

        $writer->getCurrentSheet()->setSheetView(new SheetView(freezeRow: 3, freezeColumn: 'C'));

        $headerStyle = new Style(
            fontBold: true,
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontName: Options::DEFAULT_FONT_NAME,
            cellAlignment: CellAlignment::CENTER,
            cellVerticalAlignment: CellVerticalAlignment::CENTER,
            backgroundColor: 'EEEEEE',
        );
        $customerStyle = new Style(
            fontBold: true,
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontName: Options::DEFAULT_FONT_NAME,
            // the line above each customer row separates the customers
            border: new Border(new BorderPart(BorderName::TOP, Color::BLACK, BorderWidth::THIN, BorderStyle::SOLID)),
        );
        $projectStyle = new Style(
            fontBold: true,
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontName: Options::DEFAULT_FONT_NAME,
            cellVerticalAlignment: CellVerticalAlignment::CENTER,
        );

        $valueTitle = $this->translator->trans(match ($dataType) {
            'rate' => 'revenue',
            'internalRate' => 'costs',
            default => 'duration',
        });

        // ---------------- header: two rows ----------------
        $row1 = [Cell::fromValue($this->translator->trans('customer'), $headerStyle), Cell::fromValue($this->translator->trans('project'), $headerStyle)];
        $row2 = [Cell::fromValue(null, $headerStyle), Cell::fromValue(null, $headerStyle)];
        $userTitle = $this->translator->trans('user');
        $sumTitle = $this->translator->trans('sum.total');
        foreach ($activities as $i => $activity) {
            $column = $this->getUserColumn($i);
            $row1[] = Cell::fromValue($activity['name'] ?? '', $headerStyle);
            $row1[] = Cell::fromValue(null, $headerStyle);
            $row1[] = Cell::fromValue(null, $headerStyle);
            $row2[] = Cell::fromValue($userTitle, $headerStyle);
            $row2[] = Cell::fromValue($valueTitle, $headerStyle);
            $row2[] = Cell::fromValue($sumTitle, $headerStyle);
            $options->mergeCells($column, 1, $column + 2, 1);
        }
        $row1[] = Cell::fromValue($valueTitle, $headerStyle);
        $row2[] = Cell::fromValue(null, $headerStyle);
        $options->mergeCells(0, 1, 0, 2);
        $options->mergeCells(1, 1, 1, 2);
        $options->mergeCells($lastColumn, 1, $lastColumn, 2);

        $writer->addRow(new Row($row1));
        $writer->addRow(new Row($row2));
        $currentRow = 3;

        // ---------------- body ----------------
        $projects = $stats['stats'];
        uasort($projects, fn (array $a, array $b): int => ($a['customer'] . '_' . $a['customer_id']) <=> ($b['customer'] . '_' . $b['customer_id']));

        $customer = null;
        foreach ($projects as $project) {
            $currency = $stats['projects'][$project['id']]['currency'] ?? null;
            $valueStyle = $this->getValueStyle($dataType, $currency);

            if ($customer !== $project['customer_id']) {
                $customer = $project['customer_id'];
                $cells = [Cell::fromValue($project['customer'] ?? '', $customerStyle)];
                for ($i = 1; $i <= $lastColumn; $i++) {
                    $cells[] = Cell::fromValue(null, $customerStyle);
                }
                $writer->addRow(new Row($cells));
                $currentRow++;
            }

            $rowspan = max(1, $project['max_users']);
            $firstProjectRow = $currentRow;
            $lastProjectRow = $firstProjectRow + $rowspan - 1;

            // users are accessed by position, the array keys are user IDs
            $users = [];
            foreach ($activities as $i => $activity) {
                $users[$i] = array_values($project['activities'][$activity['id']]['users'] ?? []);
            }

            for ($line = 0; $line < $rowspan; $line++) {
                $cells = [Cell::fromValue(null)];
                $cells[] = $line === 0 ? Cell::fromValue($project['name'] ?? '', $projectStyle) : Cell::fromValue(null);

                foreach ($activities as $i => $activity) {
                    $user = $users[$i][$line] ?? null;
                    if ($user !== null) {
                        $cells[] = Cell::fromValue($user['name'] ?? '');
                        $cells[] = Cell::fromValue($this->getValue($user, $dataType), $valueStyle);
                    } else {
                        $cells[] = Cell::fromValue(null);
                        $cells[] = Cell::fromValue(null);
                    }

                    $projectActivity = $project['activities'][$activity['id']] ?? null;
                    if ($line === 0 && $projectActivity !== null) {
                        $cells[] = Cell::fromValue($this->getValue($projectActivity, $dataType), $valueStyle);
                        if ($rowspan > 1) {
                            $column = $this->getUserColumn($i) + 2;
                            $options->mergeCells($column, $firstProjectRow, $column, $lastProjectRow);
                        }
                    } else {
                        $cells[] = Cell::fromValue(null);
                    }
                }

                $cells[] = $line === 0 ? Cell::fromValue($this->getValue($project, $dataType), $valueStyle) : Cell::fromValue(null);

                $writer->addRow(new Row($cells));
                $currentRow++;
            }

            if ($rowspan > 1) {
                $options->mergeCells(1, $firstProjectRow, 1, $lastProjectRow);
                $options->mergeCells($lastColumn, $firstProjectRow, $lastColumn, $lastProjectRow);
            }
        }

        $writer->close();

        return new \SplFileInfo($filename);
    }

    /**
     * @param 0|positive-int $activityIndex
     * @return 0|positive-int zero-based index of the user column of the activity at position $activityIndex
     */
    private function getUserColumn(int $activityIndex): int
    {
        return self::FIRST_ACTIVITY_COLUMN + ($activityIndex * 3);
    }

    /**
     * @param array{duration: int, rate: float, internalRate: float, ...} $values
     */
    private function getValue(array $values, string $dataType): float
    {
        return match ($dataType) {
            'rate' => round($values['rate'], 2),
            'internalRate' => round($values['internalRate'], 2),
            default => $this->duration->formatDecimal($values['duration']),
        };
    }

    private function getValueStyle(string $dataType, ?string $currency): Style
    {
        $format = self::DURATION_FORMAT;
        if ($dataType !== 'duration') {
            $format = '#,##0.00';
            // currency codes are ISO 4217 (three uppercase letters), strip everything else to keep the format valid
            $currency = preg_replace('/[^A-Z]/', '', strtoupper($currency ?? ''));
            if ($currency !== null && $currency !== '') {
                $format .= ' "' . $currency . '"';
            }
        }

        if (!\array_key_exists($format, $this->valueStyles)) {
            $this->valueStyles[$format] = new Style(
                fontSize: Options::DEFAULT_FONT_SIZE,
                fontName: Options::DEFAULT_FONT_NAME,
                cellVerticalAlignment: CellVerticalAlignment::CENTER,
                format: $format,
            );
        }

        return $this->valueStyles[$format];
    }
}
