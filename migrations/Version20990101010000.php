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
 * @version 3.0
 */
final class Version20990101010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kimai 3.0 update';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('kimai2_users');
        $table->dropColumn('api_token');
        $table->dropColumn('confirmation_token');

        $table = $schema->getTable('kimai2_timesheet');
        $table->dropColumn('category');

        $this->addSql("DELETE FROM kimai2_user_preferences WHERE `name` = 'export_decimal'");
        $this->addSql("DELETE FROM kimai2_configuration WHERE `name` = 'user.registration'");
    }

    public function down(Schema $schema): void
    {
        // the roles stay untouched: they are stored as JSON since Version20261025120000, which reverts the format in its down()

        $timesheetTable = $schema->getTable('kimai2_timesheet');
        $timesheetTable->addColumn('category', 'string', ['length' => 10, 'notnull' => true, 'default' => 'work']);

        $usersTable = $schema->getTable('kimai2_users');
        $usersTable->addColumn('api_token', 'string', ['length' => 255, 'notnull' => false, 'default' => null]);
        $usersTable->addColumn('confirmation_token', 'string', ['length' => 180, 'notnull' => false, 'default' => null]);
        $usersTable->addUniqueIndex(['confirmation_token'], 'UNIQ_B9AC5BCEC05FB297');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
