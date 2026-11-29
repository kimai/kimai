<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine\Middleware;

use App\Doctrine\Middleware\PostgreSQLDriver;
use App\Doctrine\Middleware\PostgreSQLMiddleware;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySQLDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PgSQLDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PostgreSQLMiddleware::class)]
class PostgreSQLMiddlewareTest extends TestCase
{
    public function testWrapsPostgreSQLDriver(): void
    {
        self::assertInstanceOf(PostgreSQLDriver::class, (new PostgreSQLMiddleware())->wrap(new PgSQLDriver()));
    }

    public function testDoesNotWrapOtherDrivers(): void
    {
        $driver = new MySQLDriver();

        self::assertSame($driver, (new PostgreSQLMiddleware())->wrap($driver));
    }
}
