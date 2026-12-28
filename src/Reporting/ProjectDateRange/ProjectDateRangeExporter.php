<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Reporting\ProjectDateRange;

use App\Constants;
use App\Entity\Customer;
use App\Model\ProjectBudgetStatisticModel;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes the "project date range" report into a XLSX file.
 *
 * Exports either one row per project or, if grouped by customer, one row per customer.
 *
 * @phpstan-type CustomerProjects array{customer: Customer, projects: array<ProjectBudgetStatisticModel>}
 */
final class ProjectDateRangeExporter
{
    private const DURATION_FORMAT = '[hh]:mm';
    private const MONEY_FORMAT = '#,##0.00';
    private const COLUMN_WIDTH_NAME = 30;
    private const COLUMN_WIDTH_VALUE = 15;

    /**
     * @var array<string, Style>
     */
    private array $styles = [];

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * @param array<int|string, CustomerProjects> $entries
     * @param bool $groupByCustomer one row per customer instead of one row per project
     * @param bool $showRates whether revenue, costs and profit are exported
     */
    public function export(array $entries, bool $groupByCustomer, bool $showRates): \SplFileInfo
    {
        $filename = @tempnam(sys_get_temp_dir(), 'kimai-export-xlsx');
        if (false === $filename) {
            throw new \Exception('Could not open temporary file');
        }

        $this->styles = [];

        $header = ['customer'];
        if (!$groupByCustomer) {
            $header[] = 'project';
        }
        $header[] = 'duration';
        if ($showRates) {
            $header[] = 'revenue';
            $header[] = 'costs';
            $header[] = 'profit';
        }
        $columnCount = \count($header);
        $nameColumns = $groupByCustomer ? 1 : 2;

        $options = new Options();
        $options->setColumnWidthForRange(self::COLUMN_WIDTH_NAME, 1, $nameColumns);
        $options->setColumnWidthForRange(self::COLUMN_WIDTH_VALUE, $nameColumns + 1, $columnCount);

        $writer = new Writer($options);
        $writer->openToFile($filename);
        $writer->setCreator(Constants::SOFTWARE);

        $sheetView = new SheetView();
        $sheetView->setFreezeRow(2);
        $writer->getCurrentSheet()->setSheetView($sheetView);

        $headerStyle = new Style();
        $headerStyle->setFontBold();
        $headerStyle->setBackgroundColor('EEEEEE');
        $headerStyle->setBorder(new Border(new BorderPart(Border::BOTTOM, Color::BLACK, Border::WIDTH_THIN, Border::STYLE_SOLID)));

        $totalsStyle = new Style();
        $totalsStyle->setFontBold();
        $totalsStyle->setBorder(new Border(new BorderPart(Border::TOP, Color::BLACK, Border::WIDTH_THIN, Border::STYLE_SOLID)));

        $writer->addRow(new Row(array_map(fn (string $title): Cell => Cell::fromValue($this->translator->trans($title)), $header), $headerStyle));
        $currentRow = 1;

        uasort($entries, fn (array $a, array $b): int => $a['customer']->getName() <=> $b['customer']->getName());

        $totalDuration = 0;
        $totalRevenue = 0.0;
        $totalCosts = 0.0;
        $currencies = [];

        foreach ($entries as $entry) {
            $customer = $entry['customer'];
            $currency = $customer->getCurrency();
            $currencies[$currency ?? ''] = $currency;

            $projects = $entry['projects'];
            usort($projects, fn (ProjectBudgetStatisticModel $a, ProjectBudgetStatisticModel $b): int => $a->getProject()->getName() <=> $b->getProject()->getName());

            $customerDuration = 0;
            $customerRevenue = 0.0;
            $customerCosts = 0.0;

            foreach ($projects as $project) {
                $statistic = $project->getStatistic();
                $duration = $statistic?->getDuration() ?? 0;
                $revenue = $statistic?->getRateBillable() ?? 0.0;
                $costs = $statistic?->getInternalRate() ?? 0.0;

                $customerDuration += $duration;
                $customerRevenue += $revenue;
                $customerCosts += $costs;

                if (!$groupByCustomer) {
                    $writer->addRow(new Row($this->createCells([$customer->getName(), $project->getProject()->getName()], $duration, $revenue, $costs, $currency, $showRates)));
                    $currentRow++;
                }
            }

            if ($groupByCustomer) {
                $writer->addRow(new Row($this->createCells([$customer->getName()], $customerDuration, $customerRevenue, $customerCosts, $currency, $showRates)));
                $currentRow++;
            }

            $totalDuration += $customerDuration;
            $totalRevenue += $customerRevenue;
            $totalCosts += $customerCosts;
        }

        // quick filter for all data rows, the totals row stays visible
        $writer->getCurrentSheet()->setAutoFilter(new AutoFilter(0, 1, $columnCount - 1, $currentRow));

        // money totals can only show a currency if all customers use the same one
        $totalsCurrency = \count($currencies) === 1 ? reset($currencies) : null;
        $names = [$this->translator->trans('sum.total')];
        if (!$groupByCustomer) {
            $names[] = null;
        }
        $writer->addRow(new Row($this->createCells($names, $totalDuration, $totalRevenue, $totalCosts, $totalsCurrency, $showRates), $totalsStyle));

        $writer->close();

        return new \SplFileInfo($filename);
    }

    /**
     * @param array<string|null> $names
     * @return array<Cell>
     */
    private function createCells(array $names, int $duration, float $revenue, float $costs, ?string $currency, bool $showRates): array
    {
        $cells = array_map(fn (?string $name): Cell => Cell::fromValue($name), $names);
        // Excel stores durations as fraction of days
        $cells[] = Cell::fromValue($duration / 86400, $this->getStyle(self::DURATION_FORMAT));

        if ($showRates) {
            $moneyStyle = $this->getStyle($this->getMoneyFormat($currency));
            foreach ([$revenue, $costs, $revenue - $costs] as $value) {
                $cells[] = Cell::fromValue(round($value, 2), $moneyStyle);
            }
        }

        return $cells;
    }

    private function getMoneyFormat(?string $currency): string
    {
        // currency codes are ISO 4217 (three uppercase letters), strip everything else to keep the format valid
        $currency = preg_replace('/[^A-Z]/', '', strtoupper($currency ?? ''));
        if ($currency === null || $currency === '') {
            return self::MONEY_FORMAT;
        }

        return self::MONEY_FORMAT . ' "' . $currency . '"';
    }

    private function getStyle(string $format): Style
    {
        if (!\array_key_exists($format, $this->styles)) {
            $style = new Style();
            $style->setFormat($format);
            $this->styles[$format] = $style;
        }

        return $this->styles[$format];
    }
}
