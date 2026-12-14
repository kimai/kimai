<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine\Extensions;

use App\Doctrine\Extensions\AbstractDatePart;
use App\Doctrine\Extensions\Day;
use App\Doctrine\Extensions\Month;
use App\Doctrine\Extensions\Year;
use App\Tests\Doctrine\StandaloneEntityManagerTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AbstractDatePart::class)]
#[CoversClass(Year::class)]
#[CoversClass(Month::class)]
#[CoversClass(Day::class)]
class AbstractDatePartTest extends TestCase
{
    use StandaloneEntityManagerTrait;

    /**
     * @return iterable<array{string, 'pdo_mysql'|'pdo_pgsql', string}>
     */
    public static function getTestData(): iterable
    {
        foreach (['YEAR', 'MONTH', 'DAY'] as $part) {
            yield [$part, 'pdo_mysql', $part . '(k0_.start_time)'];
            yield [$part, 'pdo_pgsql', 'CAST(EXTRACT(' . $part . ' FROM k0_.start_time) AS INTEGER)'];
        }
    }

    /**
     * @param 'pdo_mysql'|'pdo_pgsql' $driver
     */
    #[DataProvider('getTestData')]
    public function testGetSql(string $function, string $driver, string $expected): void
    {
        $sql = $this->getSql($driver, 'SELECT ' . $function . '(t.begin) FROM App\Entity\Timesheet t');
        self::assertStringContainsString($expected, $sql);
    }
}
