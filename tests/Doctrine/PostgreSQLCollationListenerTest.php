<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine;

use App\Doctrine\Platform\PostgreSQLCollation;
use App\Doctrine\PostgreSQLCollationListener;
use App\Entity\Tag;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PostgreSQLCollationListener::class)]
class PostgreSQLCollationListenerTest extends TestCase
{
    private function createTable(AbstractPlatform $platform): Table
    {
        $table = new Table('test');
        $table->addColumn('id', Types::INTEGER);
        $table->addColumn('name', Types::STRING, ['length' => 50]);
        $table->addColumn('comment', Types::TEXT);
        $table->addColumn('code', Types::STRING, ['length' => 10, 'platformOptions' => ['collation' => 'C']]);

        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        $sut = new PostgreSQLCollationListener($connection);
        $sut->postGenerateSchemaTable(new GenerateSchemaTableEventArgs(new ClassMetadata(Tag::class), new Schema(), $table));

        return $table;
    }

    public function testTextColumnsUseCollationOnPostgreSQL(): void
    {
        $table = $this->createTable(new PostgreSQLPlatform());

        self::assertSame(PostgreSQLCollation::NAME, $table->getColumn('name')->getCollation());
        self::assertSame(PostgreSQLCollation::NAME, $table->getColumn('comment')->getCollation());
        self::assertNull($table->getColumn('id')->getCollation());
        // an explicit collation is kept
        self::assertSame('C', $table->getColumn('code')->getCollation());
    }

    public function testOtherPlatformsAreNotChanged(): void
    {
        $table = $this->createTable(new MySQLPlatform());

        self::assertNull($table->getColumn('name')->getCollation());
        self::assertNull($table->getColumn('comment')->getCollation());
    }
}
