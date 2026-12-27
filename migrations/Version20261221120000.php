<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace DoctrineMigrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * API access tokens are no longer stored as cleartext, only their SHA-256 hash is persisted.
 * Existing tokens are hashed in place, so API clients keep working without changes.
 *
 * @version 2.78.0
 */
final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace cleartext API access tokens with their SHA-256 hash';
    }

    public function up(Schema $schema): void
    {
        // SHA2() returns a lowercase hex string, identical to PHPs hash('sha256', ...)
        $this->addSql('UPDATE kimai2_access_token SET token = SHA2(token, 256)');
    }

    public function down(Schema $schema): void
    {
        // hashes cannot be reverted to the cleartext tokens: users have to create new API tokens after a downgrade
        $this->preventEmptyMigrationWarning();
    }
}
