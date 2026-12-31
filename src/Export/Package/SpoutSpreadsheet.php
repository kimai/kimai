<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Export\Package;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderStyle;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AbstractWriterMultiSheets;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\CSV\Writer as CSVWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer as XLSXWriter;
use Symfony\Contracts\Translation\TranslatorInterface;

class SpoutSpreadsheet implements SpreadsheetPackage
{
    /** @var array<int, Style> */
    private array $styles = [];

    public function __construct(
        private readonly WriterInterface $writer,
        private readonly TranslatorInterface $translator,
        private readonly ?string $locale = null,
    )
    {
    }

    /**
     * @param array<Column> $columns
     */
    public function setColumns(array $columns): void
    {
        $columnCounter = \count($columns);
        if ($columnCounter === 0) {
            throw new \InvalidArgumentException('At least one column is required');
        }

        $headerStyle = new Style(
            fontBold: true,
            fontSize: Options::DEFAULT_FONT_SIZE,
            fontName: Options::DEFAULT_FONT_NAME,
            shouldWrapText: false,
            shouldShrinkToFit: true,
            border: new Border(new BorderPart(BorderName::BOTTOM, Color::BLACK, BorderWidth::THIN, BorderStyle::SOLID)),
            backgroundColor: 'EEEEEE',
        );

        $tmp = [];
        $i = 0;
        foreach ($columns as $column) {
            $title = $this->translator->trans($column->getHeader(), [], null, $this->locale);
            $tmp[] = Cell::fromValue($title, $headerStyle);
            $this->styles[$i++] = new Style(
                fontSize: Options::DEFAULT_FONT_SIZE,
                fontName: Options::DEFAULT_FONT_NAME,
                shouldWrapText: false,
                shouldShrinkToFit: true,
                format: $column->getFormat(),
            );
        }

        if ($this->writer instanceof XLSXWriter) {
            $autoFilter = new AutoFilter(0, 1, $columnCounter - 1, 1);
            $this->writer->getCurrentSheet()->setAutoFilter($autoFilter);

            $options = $this->writer->getOptions();

            $i = 1;
            foreach ($columns as $column) {
                $width = match($column->getColumnWidth()) {
                    ColumnWidth::SMALL => 10,
                    ColumnWidth::MEDIUM => 30,
                    ColumnWidth::LARGE => 50,
                    default => 15,
                };
                $options->setColumnWidth($width, $i++);
            }
        }

        $this->writer->addRow(new Row($tmp));
    }

    /**
     * @param array<int, mixed> $columns
     * @param array<string, mixed> $options
     */
    public function addRow(array $columns, array $options = []): void
    {
        $isTotalsRow = \array_key_exists('totals', $options) && $options['totals'] === true;
        if ($isTotalsRow && $this->writer instanceof CSVWriter) {
            return;
        }

        $border = new Border(new BorderPart(BorderName::TOP, Color::BLACK, BorderWidth::THIN, BorderStyle::SOLID));

        $tmp = [];
        $i = 0;
        foreach ($columns as $column) {
            $style = $this->styles[$i++];
            if ($isTotalsRow) {
                $style = $style->withFontBold(true)->withBorder($border);
            }
            if (!$isTotalsRow && \is_string($column)) {
                $tmp[] = new StringCell($column, $style);
            } else {
                $tmp[] = Cell::fromValue($column, $style); // @phpstan-ignore argument.type
            }
        }

        $this->writer->addRow(new Row($tmp));
    }

    public function open(string $filename): void
    {
        $this->writer->openToFile($filename);

        if ($this->writer instanceof AbstractWriterMultiSheets) {
            $sheetView = new SheetView();

            // deactivated, because the column order is now configurable
            //$sheetView = new SheetView(freezeRow: 2, freezeColumn: 'D');

            $this->writer->getCurrentSheet()->setSheetView($sheetView);
        }
    }

    public function save(): void
    {
        $this->writer->close();
    }
}
