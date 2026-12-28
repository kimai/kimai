<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Utils;

use App\Utils\Duration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Duration::class)]
class DurationTest extends TestCase
{
    public function testFormat(): void
    {
        $sut = new Duration();

        self::assertNull($sut->format(null));
        self::assertSame('2:38', $sut->format(9494));
    }

    public function testDecimalFormatRoundTrip(): void
    {
        $sut = new Duration();

        // a duration that is a multiple of three minutes can be expressed exactly with two
        // decimal places, so formatting and re-parsing it must return the original seconds
        for ($seconds = 180; $seconds <= 86400; $seconds += 180) {
            $decimal = (string) $sut->formatDecimal($seconds);
            self::assertSame($seconds, $sut->parseDuration($decimal, Duration::FORMAT_DECIMAL), 'Failed parsing "' . $decimal . '"');
        }
    }

    #[DataProvider('getParseDurationTestData')]
    public function testParseDurationString(int $expected, int|float|string $duration, string $mode): void
    {
        $sut = new Duration();
        self::assertEquals($expected, $sut->parseDurationString($duration));
    }

    #[DataProvider('getParseDurationTestData')]
    public function testParseDuration(int $expected, int|float|string $duration, string $mode): void
    {
        $sut = new Duration();
        self::assertEquals($expected, $sut->parseDuration($duration, $mode));
    }

    public static function getParseDurationTestData()
    {
        return [
            [3600, 1, Duration::FORMAT_DECIMAL],
            [5400, 1.5, Duration::FORMAT_DECIMAL],
            [3600, '1', Duration::FORMAT_DECIMAL],
            [5400, '1.5', Duration::FORMAT_DECIMAL],
            [5400, '1,5', Duration::FORMAT_DECIMAL],
            [-5400, '-1.5', Duration::FORMAT_DECIMAL],
            [-5400, '-1,5', Duration::FORMAT_DECIMAL],

            // decimal hours whose float representation is slightly below the exact value:
            // they must not be truncated down to the previous second, which would also
            // shift the displayed time by a full minute (e.g. 8.20 => 8:11 instead of 8:12)
            [7380, '2.05', Duration::FORMAT_DECIMAL],
            [14760, '4.10', Duration::FORMAT_DECIMAL],
            [15660, '4.35', Duration::FORMAT_DECIMAL],
            [29520, '8.20', Duration::FORMAT_DECIMAL],
            [29520, '8,20', Duration::FORMAT_DECIMAL],
            [-29520, '-8.20', Duration::FORMAT_DECIMAL],
            [30420, '8.45', Duration::FORMAT_DECIMAL],
            [31320, '8.70', Duration::FORMAT_DECIMAL],
            [32220, '8.95', Duration::FORMAT_DECIMAL],
            [58140, '16.15', Duration::FORMAT_DECIMAL],

            [0, '', Duration::FORMAT_NATURAL],
            [0, 0, Duration::FORMAT_NATURAL],

            [99, '99s', Duration::FORMAT_NATURAL],
            [7200, '2h', Duration::FORMAT_NATURAL],
            [2280, '38m', Duration::FORMAT_NATURAL],
            [9480, '2h38m', Duration::FORMAT_NATURAL],
            [9497, '2h38m17s', Duration::FORMAT_NATURAL],
            [9497, '1h96m137s', Duration::FORMAT_NATURAL],

            [0, '', Duration::FORMAT_COLON],
            [0, 0, Duration::FORMAT_COLON],

            [12420, '3:27', Duration::FORMAT_COLON],
            [12420, '3h27m', Duration::FORMAT_NATURAL],

            [48420, '13:27', Duration::FORMAT_COLON],
            [-48420, '-13:27', Duration::FORMAT_COLON],
            [48474, '13:27:54', Duration::FORMAT_COLON],
            [48474, '12:87:54', Duration::FORMAT_COLON],
            [11257200, '3127:00:00', Duration::FORMAT_COLON],
            [11257200, '3127:00', Duration::FORMAT_COLON],
            [-11257277, '-3127:01:17', Duration::FORMAT_COLON],
        ];
    }

    public static function getParseDurationInvalidData()
    {
        return [
            // invalid input
            ['13', Duration::FORMAT_COLON],
            ['13-13', Duration::FORMAT_COLON],
            ['13.13', Duration::FORMAT_COLON],
            [1111, Duration::FORMAT_NATURAL],

            // invalid modes
            [17, 'foo'],
            [12, ''],

            ['3127::00', Duration::FORMAT_COLON],
            ['00::', Duration::FORMAT_COLON],
            ['3127:00:', Duration::FORMAT_COLON],
            [':3127:00', Duration::FORMAT_COLON],
            ['::3127', Duration::FORMAT_COLON],
            ['3127:-01', Duration::FORMAT_COLON],
        ];
    }

    #[DataProvider('getParseDurationInvalidData')]
    public function testParseDurationThrowsInvalidArgumentException(string|int $duration, string $mode): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $sut = new Duration();
        $sut->parseDuration($duration, $mode);
    }
}
