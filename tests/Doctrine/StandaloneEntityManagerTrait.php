<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine;

use App\Doctrine\Extensions\Date;
use App\Doctrine\Extensions\Day;
use App\Doctrine\Extensions\JsonText;
use App\Doctrine\Extensions\Month;
use App\Doctrine\Extensions\Year;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;

/**
 * Creates an entity manager for MySQL or PostgreSQL, which generates SQL without a database server.
 */
trait StandaloneEntityManagerTrait
{
    /**
     * @param 'pdo_mysql'|'pdo_pgsql' $driver
     */
    private function createEntityManager(string $driver): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->addCustomDatetimeFunction('date', Date::class);
        $config->addCustomDatetimeFunction('day', Day::class);
        $config->addCustomDatetimeFunction('month', Month::class);
        $config->addCustomDatetimeFunction('year', Year::class);
        $config->addCustomStringFunction('json_text', JsonText::class);

        // with a server version, no connection is opened
        $connection = DriverManager::getConnection([
            'driver' => $driver,
            'serverVersion' => $driver === 'pdo_pgsql' ? '18.0' : '8.4.0',
        ], $config);

        return new EntityManager($connection, $config);
    }

    /**
     * @param 'pdo_mysql'|'pdo_pgsql' $driver
     */
    private function getSql(string $driver, string $dql): string
    {
        $sql = $this->createEntityManager($driver)->createQuery($dql)->getSQL();

        return \is_array($sql) ? implode(';', $sql) : $sql;
    }
}
