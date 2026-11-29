<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine\Middleware;

use App\Doctrine\Middleware\PostgreSQLDriver;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PostgreSQLDriver::class)]
class PostgreSQLDriverTest extends TestCase
{
    /**
     * @return iterable<array{0: array{charset?: string, host?: string}, 1: array{charset?: string, host?: string}}>
     */
    public static function getConnectParams(): iterable
    {
        yield 'utf8mb4' => [['charset' => 'utf8mb4'], ['charset' => 'UTF8']];
        yield 'utf8' => [['charset' => 'utf8'], ['charset' => 'UTF8']];
        yield 'UTF8' => [['charset' => 'UTF8'], ['charset' => 'UTF8']];
        yield 'other charset' => [['charset' => 'LATIN1'], ['charset' => 'LATIN1']];
        yield 'no charset' => [['host' => 'localhost'], ['host' => 'localhost']];
    }

    /**
     * @param array{charset?: string, host?: string} $params
     * @param array{charset?: string, host?: string} $expected
     */
    #[DataProvider('getConnectParams')]
    public function testConnectTranslatesCharset(array $params, array $expected): void
    {
        $inner = $this->createMock(Driver::class);
        $inner->expects($this->once())->method('connect')->with($expected)->willReturn($this->createStub(Connection::class));

        (new PostgreSQLDriver($inner))->connect($params);
    }
}
