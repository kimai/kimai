<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine\Middleware;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\Middleware;

/**
 * The default connection options are tuned for MySQL / MariaDB (e.g. charset "utf8mb4").
 * This middleware translates them for PostgreSQL connections.
 */
#[AsMiddleware(priority: 100)]
final class PostgreSQLMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        if (!$driver instanceof AbstractPostgreSQLDriver) {
            return $driver;
        }

        return new PostgreSQLDriver($driver);
    }
}
