<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine\Middleware;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

final class PostgreSQLDriver extends AbstractDriverMiddleware
{
    public function connect(
        #[\SensitiveParameter]
        array $params,
    ): Connection {
        // "utf8mb4" is the MySQL name for full UTF-8 support, PostgreSQL calls it "UTF8"
        if (isset($params['charset']) && \is_string($params['charset']) && str_starts_with(strtolower($params['charset']), 'utf8')) {
            $params['charset'] = 'UTF8';
        }

        return parent::connect($params);
    }
}
