<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine\Extensions;

use App\Doctrine\Extensions\Month;
use App\Tests\Doctrine\StandaloneEntityManagerTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Month::class)]
class MonthTest extends TestCase
{
    use StandaloneEntityManagerTrait;

    public function testMySql(): void
    {
        $sql = $this->getSql('pdo_mysql', 'SELECT MONTH(t.begin) FROM App\Entity\Timesheet t');
        self::assertStringContainsString('MONTH(k0_.start_time)', $sql);
    }

    public function testPostgreSql(): void
    {
        $sql = $this->getSql('pdo_pgsql', 'SELECT MONTH(t.begin) FROM App\Entity\Timesheet t');
        self::assertStringContainsString('CAST(EXTRACT(MONTH FROM k0_.start_time) AS INTEGER)', $sql);
    }
}
