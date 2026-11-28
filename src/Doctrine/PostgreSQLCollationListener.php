<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine;

use App\Doctrine\Platform\PostgreSQLCollation;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Applies the case- and accent-insensitive collation to all text columns on PostgreSQL,
 * like "default_table_options.collation" does for MySQL and MariaDB.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final class PostgreSQLCollationListener
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $args): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if (!$platform instanceof PostgreSQLPlatform) {
            return;
        }

        foreach ($args->getClassTable()->getColumns() as $column) {
            $type = $column->getType();
            if (!$type instanceof StringType && !$type instanceof TextType) {
                continue;
            }

            if ($column->getCollation() !== null) {
                continue;
            }

            $column->setPlatformOption('collation', PostgreSQLCollation::NAME);
        }
    }
}
