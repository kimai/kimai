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
use App\Form\ChoiceList\IdentifierRangeChoiceLoader;
use App\Form\Extension\EntityIdentifierExtension;
use App\Repository\Query\BaseFormTypeQuery;
use App\Repository\UserRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * IDs that do not fit into the integer ID column must behave like unknown IDs on all databases:
 * MySQL finds nothing, while PostgreSQL would raise an error.
 */
#[CoversClass(Identifier::class)]
#[CoversClass(IdentifierRangeChoiceLoader::class)]
#[CoversClass(EntityIdentifierExtension::class)]
#[CoversClass(BaseFormTypeQuery::class)]
#[Group('integration')]
class InvalidIdentifierTest extends APIControllerBaseTestCase
{
    private const string OUT_OF_RANGE = '99999999999';

    /**
     * @return iterable<array{0: string, 1: int}>
     */
    public static function getApiFilterData(): iterable
    {
        foreach (['customer', 'customers[]', 'project', 'projects[]', 'activity', 'activities[]', 'user', 'users[]'] as $name) {
            yield ['/api/timesheets?' . $name . '=' . self::OUT_OF_RANGE, 200];
        }
        yield ['/api/projects?customers[]=' . self::OUT_OF_RANGE, 200];
        yield ['/api/activities?projects[]=' . self::OUT_OF_RANGE, 200];
        yield ['/api/invoices?customers[]=' . self::OUT_OF_RANGE, 200];
        yield ['/api/timesheets/' . self::OUT_OF_RANGE, 404];
        yield ['/api/projects/' . self::OUT_OF_RANGE . '/rates', 404];
    }

    #[DataProvider('getApiFilterData')]
    public function testApiFilter(string $url, int $expectedStatus): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $client->request('GET', $url);
        self::assertSame($expectedStatus, $client->getResponse()->getStatusCode());
    }

    /**
     * @return iterable<array{0: string, 1: array<string, mixed>}>
     */
    public static function getApiFormData(): iterable
    {
        $timesheet = ['project' => 1, 'activity' => 1, 'begin' => '2020-01-01T10:00:00', 'end' => '2020-01-01T11:00:00'];

        yield ['/api/timesheets', array_merge($timesheet, ['project' => self::OUT_OF_RANGE])];
        yield ['/api/timesheets', array_merge($timesheet, ['activity' => self::OUT_OF_RANGE])];
        yield ['/api/timesheets', array_merge($timesheet, ['user' => self::OUT_OF_RANGE])];
        yield ['/api/projects', ['name' => 'foo', 'customer' => self::OUT_OF_RANGE]];
        yield ['/api/projects', ['name' => 'foo', 'customer' => '-2147483649']];
        yield ['/api/activities', ['name' => 'foo', 'project' => self::OUT_OF_RANGE]];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('getApiFormData')]
    public function testApiForm(string $url, array $data): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->request($client, $url, 'POST', [], json_encode($data, JSON_THROW_ON_ERROR));
        self::assertSame(400, $client->getResponse()->getStatusCode());
    }

    /**
     * @return iterable<array{0: string, 1: int}>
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
        yield ['/en/admin/project/' . self::OUT_OF_RANGE . '/details', 404];
        yield ['/en/admin/project/2147483648/details', 404];
        yield ['/en/admin/project/foo/details', 404];
        yield ['/en/admin/customer/foo/details', 404];
        yield ['/en/admin/activity/foo/details', 404];
    }

    #[DataProvider('getWebData')]
    public function testWeb(string $url, int $expectedStatus): void
    {
        $client = self::createClient();
        /** @var UserRepository $repository */
        $repository = self::getContainer()->get(UserRepository::class);
        $user = $repository->findByUsername(UserFixtures::USERNAME_SUPER_ADMIN);
        self::assertNotNull($user);
        $client->loginUser($user, 'secured_area');

        $client->request('GET', $url);
        self::assertSame($expectedStatus, $client->getResponse()->getStatusCode());
    }
}
