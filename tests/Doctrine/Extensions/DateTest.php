<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine\Extensions;

use App\Doctrine\Extensions\Date;
use App\Tests\Doctrine\StandaloneEntityManagerTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(Date::class)]
class DateTest extends TestCase
{
    use StandaloneEntityManagerTrait;

    /**
     * @param 'pdo_mysql'|'pdo_pgsql' $driver
     */
    #[TestWith(['pdo_mysql'])]
    #[TestWith(['pdo_pgsql'])]
    public function testGetSql(string $driver): void
    {
        $sql = $this->getSql($driver, 'SELECT DATE(t.begin) FROM App\Entity\Timesheet t');
        self::assertStringContainsString('CAST(k0_.start_time AS DATE)', $sql);
    }
}
