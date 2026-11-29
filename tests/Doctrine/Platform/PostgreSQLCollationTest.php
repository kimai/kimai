<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine\Platform;

use App\Doctrine\Platform\PostgreSQLCollation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PostgreSQLCollation::class)]
class PostgreSQLCollationTest extends TestCase
{
    public function testGetCreateSQL(): void
    {
        self::assertSame(
            "CREATE COLLATION IF NOT EXISTS kimai_unicode_ci (provider = icu, locale = 'und-u-ks-level1', deterministic = false)",
            PostgreSQLCollation::getCreateSQL()
        );
    }
}
