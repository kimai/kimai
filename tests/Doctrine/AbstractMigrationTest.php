<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(AbstractMigration::class)]
#[Group('integration')]
class AbstractMigrationTest extends KernelTestCase
{
    private function getConnection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function createMigration(Connection $connection): AbstractMigration
    {
        return new class($connection, new NullLogger()) extends AbstractMigration {
            public function up(Schema $schema): void
            {
                $this->preventEmptyMigrationWarning();
            }
        };
    }

    public function testPreventEmptyMigrationWarningIsExecutable(): void
    {
        $connection = $this->getConnection();
        $migration = $this->createMigration($connection);
        $migration->up(new Schema());

        $queries = $migration->getSql();
        self::assertCount(1, $queries);

        // throws if the database does not accept the statement
        $connection->executeQuery($queries[0]->getStatement());
    }

    public function testPreUpAcceptsInstalledDatabase(): void
    {
        $connection = $this->getConnection();
        $migration = $this->createMigration($connection);

        // throws if the platform or schema is not supported
        $migration->preUp($connection->createSchemaManager()->introspectSchema());
        self::assertCount(0, $migration->getSql());
    }

    public function testPreUpRejectsEmptyPostgreSQLDatabase(): void
    {
        $connection = $this->getConnection();
        $migration = $this->createMigration($connection);

        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // the migrations create the schema of new MySQL / MariaDB databases
            $migration->preUp(new Schema());
            self::assertCount(0, $migration->getSql());

            return;
        }

        $this->expectException(AbortMigration::class);
        $migration->preUp(new Schema());
    }
}
