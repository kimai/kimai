<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(User::class)]
#[Group('integration')]
class UserValidationTest extends KernelTestCase
{
    use EntityValidationTestTrait;

    public static function getInvalidTestData()
    {
        return [
            ['', ''],
            ['x', 'test@'], // too short username
            [str_pad('#', 65, '-'), 'test@x.'], // too long username
        ];
    }

    #[DataProvider('getInvalidTestData')]
    public function testInvalidValues(string $username, string $email, $roles = []): void
    {
        $defaultFields = [
            'username', 'email'
        ];

        $user = new User();
        $user->setUserIdentifier($username);
        $user->setEmail($email);
        if (!empty($roles)) {
            $user->setRoles($roles);
            $defaultFields[] = 'roles';
        }

        $this->assertHasViolationForField($user, $defaultFields, ['Profile']);
    }

    public function testInvalidRoles(): void
    {
        $user = new User();
        $user->setUserIdentifier('foo');
        $user->setEmail('foo@example.com');
        $user->setRoles(['xxxxxx']);

        $this->assertHasViolationForField($user, ['roles'], ['RolesUpdate']);
    }

    public function testValidRoles(): void
    {
        $user = new User();
        $user->setUserIdentifier('foo');
        $user->setEmail('foo@example.com');
        $user->setRoles(['ROLE_TEAMLEAD']);

        $this->assertHasNoViolations($user, ['RolesUpdate']);
    }

    public static function getValidTestData()
    {
        return [
            [str_pad('#', 8, '-'), 'test@x.x'], // shortest possible username
            [str_pad('#', 64, '-'), 'test@x.x'], // longest possible username
        ];
    }

    #[DataProvider('getValidTestData')]
    public function testValidValues(string $username, string $email, $roles = []): void
    {
        $user = new User();
        $user->setUserIdentifier($username);
        $user->setEmail($email);
        if (!empty($roles)) {
            $user->setRoles($roles);
        }

        $this->assertHasNoViolations($user, ['Profile']);
    }
}
