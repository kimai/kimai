<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine;

use App\Doctrine\PostgreSQLInstaller;
use App\Entity\User;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ClassMetadataFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The installation itself is tested in CI by running "kimai:install" on an empty PostgreSQL database,
 * the test database is created by the same installer (see AbstractResetCommand).
 */
#[CoversClass(PostgreSQLInstaller::class)]
#[Group('integration')]
class PostgreSQLInstallerTest extends KernelTestCase
{
    private function getEntityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    public function testIsPostgreSQL(): void
    {
        $entityManager = $this->getEntityManager();
        $sut = new PostgreSQLInstaller($entityManager);

        self::assertSame($entityManager->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform, $sut->isPostgreSQL());
    }

    public function testInstalledDatabaseIsNotEmpty(): void
    {
        $sut = new PostgreSQLInstaller($this->getEntityManager());

        self::assertFalse($sut->isEmptyDatabase());
    }

    public function testCheckRequirements(): void
    {
        $sut = new PostgreSQLInstaller($this->getEntityManager());

        if (!$sut->isPostgreSQL()) {
            self::markTestSkipped('Requires PostgreSQL');
        }

        // throws if the server does not fulfill the requirements
        $sut->checkRequirements();
        self::assertTrue($sut->isPostgreSQL());
    }

    public function testInstallFailsOnExistingSchema(): void
    {
        $sut = new PostgreSQLInstaller($this->getEntityManager());

        if (!$sut->isPostgreSQL()) {
            self::markTestSkipped('Requires PostgreSQL');
        }

        $this->expectException(\Exception::class);
        $sut->install();
    }

    public function testGetCoreMetadataExcludesPlugins(): void
    {
        $core = new ClassMetadata(User::class);
        // any class outside of the App\Entity namespace, like the entities of plugins
        $plugin = new ClassMetadata(\stdClass::class);

        $factory = $this->createMock(ClassMetadataFactory::class);
        $factory->method('getAllMetadata')->willReturn([$plugin, $core]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getMetadataFactory')->willReturn($factory);

        $sut = new PostgreSQLInstaller($entityManager);

        self::assertSame([$core], $sut->getCoreMetadata());
    }

    public function testGetCoreMetadataContainsAllCoreEntities(): void
    {
        $entityManager = $this->getEntityManager();
        $sut = new PostgreSQLInstaller($entityManager);

        $metadata = $sut->getCoreMetadata();
        self::assertNotEmpty($metadata);
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $classMetadata) {
            if (str_starts_with($classMetadata->getName(), 'App\\Entity\\')) {
                self::assertContains($classMetadata, $metadata);
            }
        }
    }
}
