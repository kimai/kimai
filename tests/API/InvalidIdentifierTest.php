<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\API;

use App\DataFixtures\UserFixtures;
use App\Doctrine\Identifier;
use App\Entity\User;
use App\Repository\Query\BaseFormTypeQuery;
use App\Repository\UserRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * IDs that do not fit into the integer ID column must behave like unknown IDs.
 */
#[CoversClass(Identifier::class)]
#[CoversClass(BaseFormTypeQuery::class)]
#[Group('integration')]
class InvalidIdentifierTest extends APIControllerBaseTestCase
{
    private const string OUT_OF_RANGE = '99999999999';

    /**
     * @return iterable<array{0: string, 1: int}>
     */
    public static function getApiData(): iterable
    {
        foreach (['customer', 'customers[]', 'project', 'projects[]', 'activity', 'activities[]', 'user', 'users[]'] as $name) {
            yield ['/api/timesheets?' . $name . '=' . self::OUT_OF_RANGE, 200];
        }
        yield ['/api/projects?customers[]=' . self::OUT_OF_RANGE, 200];
        yield ['/api/activities?projects[]=' . self::OUT_OF_RANGE, 200];
        yield ['/api/invoices?customers[]=' . self::OUT_OF_RANGE, 200];
        yield ['/api/timesheets/' . self::OUT_OF_RANGE, 404];
        yield ['/api/projects/' . self::OUT_OF_RANGE . '/rates', 404];
        yield ['/api/customers/2147483648', 404];
        yield ['/api/activities/foo', 404];
    }

    #[DataProvider('getApiData')]
    public function testApi(string $url, int $expectedStatus): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $client->request('GET', $url);
        self::assertSame($expectedStatus, $client->getResponse()->getStatusCode());
    }

    /**
     * @return iterable<array{0: string, 1: int, 2?: string}>
     */
    public static function getWebData(): iterable
    {
        yield ['/en/timesheet/?customers[]=' . self::OUT_OF_RANGE, 200];
        yield ['/en/timesheet/?projects[]=' . self::OUT_OF_RANGE, 200];
        yield ['/en/timesheet/?activities[]=' . self::OUT_OF_RANGE, 200];
        yield ['/en/team/timesheet/?teams[]=' . self::OUT_OF_RANGE, 200];
        yield ['/en/admin/project/?customers[]=' . self::OUT_OF_RANGE, 200];
        yield ['/en/admin/activity/?projects[]=' . self::OUT_OF_RANGE, 200];
        yield ['/en/export/?projects[]=' . self::OUT_OF_RANGE, 200];
        yield ['/en/invoice/show?id=' . self::OUT_OF_RANGE, 200];
        yield ['/en/timesheet/?tags=' . self::OUT_OF_RANGE, 200];
        yield ['/en/admin/project/' . self::OUT_OF_RANGE . '/details', 404];
        yield ['/en/admin/project/2147483648/details', 404];
        yield ['/en/admin/project/foo/details', 404];
        yield ['/en/admin/customer/foo/details', 404];
        yield ['/en/admin/activity/foo/details', 404];
        yield ['/en/admin/teams/' . self::OUT_OF_RANGE . '/edit', 404];
        yield ['/en/admin/permissions/roles/' . self::OUT_OF_RANGE . '/delete/token', 404];
        yield ['/en/admin/permissions/roles/' . self::OUT_OF_RANGE . '/view_user/1/token', 404, 'POST'];
        yield ['/en/admin/permissions/roles/foo/view_user/1/token', 404, 'POST'];
    }

    #[DataProvider('getWebData')]
    public function testWeb(string $url, int $expectedStatus, string $method = 'GET'): void
    {
        $client = self::createClient();
        /** @var UserRepository $repository */
        $repository = self::getContainer()->get(UserRepository::class);
        $user = $repository->findByUsername(UserFixtures::USERNAME_SUPER_ADMIN);
        self::assertNotNull($user);
        $client->loginUser($user, 'secured_area');

        $client->request($method, $url);
        self::assertSame($expectedStatus, $client->getResponse()->getStatusCode());
    }
}
