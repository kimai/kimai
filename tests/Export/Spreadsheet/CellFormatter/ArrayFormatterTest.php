<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Export\Spreadsheet\CellFormatter;

use App\Export\Spreadsheet\CellFormatter\ArrayFormatter;
use App\Export\Spreadsheet\CellFormatter\CellFormatterInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(ArrayFormatter::class)]
class ArrayFormatterTest extends AbstractFormatterTestCase
{
    protected function getFormatter(): CellFormatterInterface
    {
        return new ArrayFormatter();
    }

    /**
     * @return string[]
     */
    protected function getActualValue(): array
    {
        return ['test', 'foo', 'bar'];
    }

    protected function getExpectedValue(): string
    {
        return 'test;foo;bar';
    }

    public function testFormattedValueWithInvalidValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Unsupported value given, only array is supported');

        $spreadsheet = new Spreadsheet();
        $worksheet = $spreadsheet->getActiveSheet();

        $sut = $this->getFormatter();
        $sut->setFormattedValue($worksheet, 1, 1, 'sdfsdf');
    }
}
