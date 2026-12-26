<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\WorkingTime\Model;

use App\WorkingTime\Model\YearSummary;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(YearSummary::class)]
class YearSummaryTest extends TestCase
{
    public function testDefaults(): void
    {
        $monthDate = new \DateTimeImmutable();
        $sut = new YearSummary($monthDate, 'Foo-Bar');
        self::assertSame('Foo-Bar', $sut->getTitle());
        self::assertSame(0, $sut->getExpectedTime());
        self::assertSame(0, $sut->getActualTime());
    }

    public function testWithSummary(): void
    {
        $monthDate = new \DateTimeImmutable('2020-01-01');
        $sut = new YearSummary($monthDate, 'Foo-Bar');

        $monthSummary = $sut->getMonth(new \DateTimeImmutable('2020-04-27'));
        $monthSummary->setActualTime(35679);
        $monthSummary->setExpectedTime(135679);

        $monthSummary = $sut->getMonth(new \DateTimeImmutable('2020-07-27'));
        $monthSummary->setActualTime(95679);
        $monthSummary->setExpectedTime(235679);

        self::assertSame(131358, $sut->getActualTime());
        self::assertSame(371358, $sut->getExpectedTime());
    }
}
