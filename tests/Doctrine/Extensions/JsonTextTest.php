<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine\Extensions;

use App\Doctrine\Extensions\JsonText;
use App\Tests\Doctrine\StandaloneEntityManagerTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JsonText::class)]
class JsonTextTest extends TestCase
{
    use StandaloneEntityManagerTrait;

    public function testMySql(): void
    {
        $sql = $this->getSql('pdo_mysql', 'SELECT u.id FROM App\Entity\User u WHERE JSON_TEXT(u.roles) LIKE :role');
        self::assertStringContainsString('WHERE k0_.roles LIKE ?', $sql);
    }

    public function testPostgreSql(): void
    {
        $sql = $this->getSql('pdo_pgsql', 'SELECT u.id FROM App\Entity\User u WHERE JSON_TEXT(u.roles) LIKE :role');
        self::assertStringContainsString('WHERE CAST(k0_.roles AS TEXT) LIKE ?', $sql);
    }
}
