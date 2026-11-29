<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine;

use App\Doctrine\Platform\PostgreSQLCollation;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Creates the database schema for new PostgreSQL installations.
 *
 * The existing Doctrine migrations contain the MySQL / MariaDB history of Kimai and cannot run on PostgreSQL.
 * New PostgreSQL databases are created from the entity mapping instead. Afterwards all existing migrations
 * have to be marked as executed ("doctrine:migrations:version --add --all"), so only migrations added later will run.
 *
 * @see https://symfony.com/doc/current/bundles/DoctrineMigrationsBundle/index.html#generating-migrations-automatically
 */
final class PostgreSQLInstaller
{
    public const int MINIMUM_VERSION = 18;
    private const string CORE_NAMESPACE = 'App\\Entity\\';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    )
    {
    }

    public function isPostgreSQL(): bool
    {
        return $this->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    /**
     * Returns true if the database does not contain the Kimai tables yet.
     */
    public function isEmptyDatabase(): bool
    {
        $userTable = $this->entityManager->getClassMetadata(User::class)->getTableName();

        return !$this->getConnection()->createSchemaManager()->tablesExist([$userTable]);
    }

    /**
     * @throws \RuntimeException if the database server does not fulfill the requirements
     */
    public function checkRequirements(): void
    {
        $connection = $this->getConnection();

        $version = $connection->getServerVersion();
        if (version_compare($version, (string) self::MINIMUM_VERSION, '<')) {
            throw new \RuntimeException(\sprintf('PostgreSQL %s or later is required, found version %s.', self::MINIMUM_VERSION, $version));
        }

        $icu = $connection->fetchOne("SELECT 1 FROM pg_collation WHERE collprovider = 'i' LIMIT 1");
        if ($icu === false) {
            throw new \RuntimeException('PostgreSQL must be built with ICU support, which is required for case-insensitive collations.');
        }
    }

    /**
     * Creates collation, tables and initial data.
     */
    public function install(): void
    {
        $this->checkRequirements();

        $this->getConnection()->executeStatement(PostgreSQLCollation::getCreateSQL());

        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->createSchema($this->getCoreMetadata());

        $this->insertInitialData();
    }

    /**
     * Returns the entity metadata of the Kimai core.
     *
     * Plugins create their tables with their own migrations (see "kimai:plugins --install"),
     * which would fail if their tables were already created here.
     *
     * @return list<ClassMetadata<object>>
     */
    public function getCoreMetadata(): array
    {
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();

        return array_values(array_filter($metadata, static fn (ClassMetadata $classMetadata): bool => str_starts_with($classMetadata->getName(), self::CORE_NAMESPACE)));
    }

    /**
     * Data that MySQL / MariaDB installations receive from migrations.
     */
    private function insertInitialData(): void
    {
        // see migration Version20260802183206
        $this->getConnection()->insert('kimai2_configuration', ['name' => 'defaults.customer.language', 'value' => 'en']);
    }

    private function getConnection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
