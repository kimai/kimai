<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\API;

use App\DataFixtures\UserFixtures;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\ProjectComment;
use App\Entity\ProjectMeta;
use App\Entity\ProjectRate;
use App\Entity\RateInterface;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Repository\ActivityRepository;
use App\Repository\ProjectRateRepository;
use App\Repository\ProjectRepository;
use App\Repository\Query\ActivityQuery;
use App\Repository\Query\VisibilityInterface;
use App\Tests\DataFixtures\ProjectFixtures;
use App\Tests\Mocks\ProjectTestMetaFieldSubscriberMock;
use App\Tests\Mocks\ProjectTestUrlMetaFieldSubscriberMock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
class ProjectControllerTest extends APIControllerBaseTestCase
{
    /**
     * Budget fields are only visible for users with the "budget" / "time" permission
     */
    private const BUDGET_FIELDS = ['budget', 'timeBudget', 'budgetType'];

    use RateControllerTestTrait;

    protected function getRateUrlByRate(RateInterface $rate, bool $isCollection): string
    {
        self::assertInstanceOf(ProjectRate::class, $rate);
        self::assertNotNull($rate->getProject());
        self::assertNotNull($rate->getProject()->getId());

        if ($isCollection) {
            return $this->getRateUrl($rate->getProject()->getId());
        }

        return $this->getRateUrl($rate->getProject()->getId(), $rate->getId());
    }

    protected function getRateUrl(?int $id = 1, ?int $rateId = null): string
    {
        if (null !== $rateId) {
            return \sprintf('/api/projects/%s/rates/%s', $id, $rateId);
        }

        return \sprintf('/api/projects/%s/rates', $id);
    }

    protected function importTestRates($id): array
    {
        /** @var ProjectRateRepository $rateRepository */
        $rateRepository = $this->getEntityManager()->getRepository(ProjectRate::class);
        /** @var ProjectRepository $repository */
        $repository = $this->getEntityManager()->getRepository(Project::class);
        /** @var Project|null $project */
        $project = $repository->find($id);

        if (null === $project) {
            $project = new Project();
            $project->setName('foooo');
            $project->setCustomer($this->getEntityManager()->getRepository(Customer::class)->find(1));
            $repository->saveProject($project);
        }

        $rate1 = new ProjectRate();
        $rate1->setProject($project);
        $rate1->setRate(17.45);
        $rate1->setIsFixed(false);

        $rateRepository->saveRate($rate1);

        $rate2 = new ProjectRate();
        $rate2->setProject($project);
        $rate2->setRate(99);
        $rate2->setInternalRate(9);
        $rate2->setIsFixed(true);
        $rate2->setUser($this->getUserByName(UserFixtures::USERNAME_USER));

        $rateRepository->saveRate($rate2);

        return [$rate1, $rate2];
    }

    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/api/projects');
    }

    /**
     * Budget fields are part of the collection for users with the "budget" and
     * "time" permission, they were missing completely before 2.66.
     */
    public function testGetCollectionIncludesBudgetsWithPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $em = $this->getEntityManager();

        $customer = new Customer('budget customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('with budgets');
        $project->setCustomer($customer);
        $project->setBudget(1234.56);
        $project->setTimeBudget(3600);
        $project->setBudgetType('month');
        $em->persist($project);
        $em->flush();

        $this->assertAccessIsGranted($client, '/api/projects');
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        $found = false;
        foreach ($result as $row) {
            self::assertIsArray($row);
            self::assertApiResponseTypeStructure('ProjectCollection', $row);
            if ($row['id'] === $project->getId()) {
                $found = true;
                self::assertEquals(1234.56, $row['budget']);
                self::assertEquals(3600, $row['timeBudget']);
                self::assertEquals('month', $row['budgetType']);
            }
        }
        self::assertTrue($found);
    }

    public function testGetCollection(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->assertAccessIsGranted($client, '/api/projects');

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertNotEmpty($result);
        self::assertEquals(1, \count($result));
        self::assertIsArray($result[0]);
        self::assertApiResponseTypeStructure('ProjectCollection', $result[0], self::BUDGET_FIELDS);
    }

    public function testGetCollectionWithoutPaginationReturnsAll(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $fixture = new ProjectFixtures(60);
        $fixture->setIsVisible(true);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/api/projects');
        $response = $client->getResponse();
        self::assertFalse($response->headers->has('X-Page'));

        $content = $response->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertCount(61, $result);
    }

    public function testGetCollectionWithPagination(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $fixture = new ProjectFixtures(11);
        $fixture->setIsVisible(true);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/api/projects', 'GET', ['orderBy' => 'id']);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $all = json_decode($content, true);
        self::assertIsArray($all);
        self::assertCount(12, $all);

        $this->assertAccessIsGranted($client, '/api/projects', 'GET', ['orderBy' => 'id', 'page' => 2, 'size' => 5]);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        $this->assertPagination($client->getResponse(), 2, 5, 3, 12);
        self::assertEquals(array_column(\array_slice($all, 5, 5), 'id'), array_column($result, 'id'));
        self::assertIsArray($result[0]);
        self::assertApiResponseTypeStructure('ProjectCollection', $result[0], self::BUDGET_FIELDS);
    }

    public function testGetCollectionWithSizeOnly(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $fixture = new ProjectFixtures(11);
        $fixture->setIsVisible(true);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/api/projects', 'GET', ['size' => 5]);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertCount(5, $result);
        $this->assertPagination($client->getResponse(), 1, 5, 3, 12);
    }

    public function testGetCollectionFailsWith404OnOutOfRangePage(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        // the last page exists, the one after it does not
        $this->assertAccessIsGranted($client, '/api/projects', 'GET', ['size' => 2]);
        $lastPage = (int) $client->getResponse()->headers->get('X-Total-Pages');
        self::assertGreaterThan(0, $lastPage);
        $this->assertAccessIsGranted($client, '/api/projects', 'GET', ['page' => $lastPage, 'size' => 2]);
        $this->request($client, '/api/projects', 'GET', ['page' => $lastPage + 1, 'size' => 2]);
        $this->assertApiException($client->getResponse(), ['code' => Response::HTTP_NOT_FOUND, 'message' => 'Not Found']);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    #[DataProvider('getInvalidPaginationParameters')]
    public function testGetCollectionWithInvalidPagination(array $parameters): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->assertInvalidPaginationIsRejected($client, '/api/projects', $parameters);
    }

    /**
     * @param array<string, int> $parameters
     */
    #[DataProvider('getFallbackPaginationParameters')]
    public function testGetCollectionWithFallbackPagination(array $parameters, int $page, int $pageSize): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->assertPaginationFallback($client, '/api/projects', $parameters, $page, $pageSize);
    }

    /**
     * @return array{0: Project, 1: Project, 2: Project, 3: Project, 4: Project}
     */
    protected function loadProjectTestData(): array
    {
        $em = $this->getEntityManager();

        /** @var Customer $customer */
        $customer = $em->getRepository(Customer::class)->find(1);

        $customer2 = new Customer('first one');
        $customer2->setVisible(false);
        $customer2->setCountry('de');
        $customer2->setTimezone('Europe/Berlin');
        $em->persist($customer2);

        $customer3 = new Customer('second one');
        $customer3->setCountry('at');
        $customer3->setTimezone('Europe/Vienna');
        $em->persist($customer3);

        $project1 = new Project();
        $project1->setName('first');
        $project1->setVisible(false);
        $project1->setCustomer($customer2);
        $em->persist($project1);

        $project2 = new Project();
        $project2->setName('second');
        $project2->setVisible(false);
        $project2->setCustomer($customer);
        $em->persist($project2);

        $project3 = new Project();
        $project3->setName('third');
        $project3->setVisible(true);
        $project3->setCustomer($customer2);
        $em->persist($project3);

        $project4 = new Project();
        $project4->setName('fourth');
        $project4->setVisible(true);
        $project4->setCustomer($customer3);
        $em->persist($project4);

        $project5 = new Project();
        $project5->setName('fifth');
        $project5->setVisible(true);
        $project5->setCustomer($customer);

        // add meta fields
        $meta = new ProjectMeta();
        $meta->setName('bar')->setValue('foo')->setIsVisible(false);
        $project5->setMetaField($meta);
        $meta = new ProjectMeta();
        $meta->setName('foo')->setValue('bar')->setIsVisible(true);
        $project5->setMetaField($meta);
        $em->persist($project5);

        // and a team
        $team = new Team('Testing project team');
        $team->addTeamlead($this->getUserByRole(User::ROLE_USER));
        $team->addCustomer($customer);
        $team->addProject($project5);
        $team->addUser($this->getUserByRole(User::ROLE_TEAMLEAD));
        $em->persist($team);

        $project = (new Project())->setName('sixth')->setVisible(false)->setCustomer($customer3);
        $em->persist($project);

        $em->flush();

        return [
            $project1,
            $project2,
            $project3,
            $project4,
            $project5,
        ];
    }

    #[DataProvider('getCollectionTestData')]
    public function testGetCollectionWithParams(string $url, ?int $project, array $parameters, array $expected): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $imports = $this->loadProjectTestData();

        $customerId = $project !== null ? $imports[$project]->getCustomer()?->getId() : null;

        if ($customerId !== null) {
            if (\array_key_exists('customer', $parameters)) {
                $parameters['customer'] = $customerId;
            }
            if (\array_key_exists('customers', $parameters)) {
                if (!\is_array($parameters['customers'])) {
                    throw new \InvalidArgumentException('customers needs to be an array');
                }
                $count = \count($parameters['customers']);
                if ($count === 2) {
                    $parameters['customers'] = [$customerId, $customerId];
                } elseif ($count === 1) {
                    $parameters['customers'] = [$customerId];
                } else {
                    throw new \InvalidArgumentException('Invalid count for customers');
                }
            }
        }

        $this->assertAccessIsGranted($client, $url, 'GET', $parameters);

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertEquals(\count($expected), \count($result), 'Found wrong amount of projects');

        // the fixture team of the current user covers this customer, so the
        // "time_team_project" permission of a ROLE_USER reveals the time budget
        // fields of its projects - but never the monetary budget
        $teamCustomerId = $imports[4]->getCustomer()?->getId();

        for ($i = 0; $i < \count($expected); $i++) {
            $project = $result[$i];
            self::assertIsArray($project);
            $removeFields = $project['customer'] === $teamCustomerId ? ['budget'] : self::BUDGET_FIELDS;
            self::assertApiResponseTypeStructure('ProjectCollection', $project, $removeFields);
            if ($customerId !== null) {
                self::assertEquals($customerId, $project['customer']);
            }
        }
    }

    /**
     * @return \Generator<array<mixed>>
     */
    public static function getCollectionTestData(): iterable
    {
        // if you wonder why: case-sensitive ordering feels strange ... "Title" > "fifth”
        yield ['/api/projects', null, [], [[true, 1], [false, 1], [false, 3]]];
        yield ['/api/projects', 1, ['customer' => '1'], [[true, 1], [false, 1]]];
        yield ['/api/projects', 1, ['customer' => '1', 'visible' => VisibilityInterface::SHOW_VISIBLE], [[true, 1], [false, 1]]];
        yield ['/api/projects', 1, ['customer' => '1', 'visible' => VisibilityInterface::SHOW_BOTH], [[true, 1], [false, 1], [false, 1]]];
        yield ['/api/projects', 1, ['customer' => '1', 'visible' => VisibilityInterface::SHOW_HIDDEN], [[false, 1]]];
        // customer is invisible => query only returns results for VisibilityInterface::SHOW_BOTH
        yield ['/api/projects', 0, ['customer' => '2', 'visible' => VisibilityInterface::SHOW_VISIBLE], []];
        yield ['/api/projects', 0, ['customer' => '2', 'visible' => VisibilityInterface::SHOW_BOTH], [[false, 2], [false, 2]]];
        yield ['/api/projects', 0, ['customer' => '2', 'customers' => ['2'], 'visible' => VisibilityInterface::SHOW_BOTH], [[false, 2], [false, 2]]];
        yield ['/api/projects', 0, ['customers' => ['2', '2'], 'visible' => VisibilityInterface::SHOW_BOTH], [[false, 2], [false, 2]]];
        yield ['/api/projects', 0, ['customer' => '2', 'visible' => VisibilityInterface::SHOW_HIDDEN], []];
        yield ['/api/projects', 0, ['customer' => '2', 'visible' => VisibilityInterface::SHOW_HIDDEN, 'start' => '2010-12-11', 'end' => '2030-12-11'], []];
        yield ['/api/projects', 0, ['customers' => ['2'], 'visible' => VisibilityInterface::SHOW_HIDDEN, 'start' => '2010-12-11', 'end' => '2030-12-11'], []];
        yield ['/api/projects', 0, ['customers' => ['2', '2'], 'visible' => VisibilityInterface::SHOW_HIDDEN, 'start' => '2010-12-11', 'end' => '2030-12-11'], []];
    }

    public function testGetEntityIsSecure(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/api/projects/1');
    }

    public function testGetEntity(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertAccessIsGranted($client, '/api/projects/1');

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
    }

    public function testGetEntityComplex(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $em = $this->getEntityManager();

        $customer = new Customer('first one');
        $customer->setVisible(true);
        $customer->setCountry('de');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $orderDate = new \DateTime('2019-11-29 14:35:17', new \DateTimeZone('Pacific/Tongatapu'));
        $startDate = new \DateTime('2020-01-07 18:19:20', new \DateTimeZone('Pacific/Tongatapu'));
        $endDate = new \DateTime('2021-03-23 00:00:01', new \DateTimeZone('Pacific/Tongatapu'));

        $project = new Project();
        $project->setName('first');
        $project->setVisible(true);
        $project->setCustomer($customer);
        $project->setOrderDate($orderDate);
        $project->setStart($startDate);
        $project->setEnd($endDate);
        $project->setLockedUntil(new \DateTimeImmutable('2021-01-31 23:59:59', new \DateTimeZone('Pacific/Tongatapu')));
        $em->persist($project);
        $em->flush();

        $this->assertAccessIsGranted($client, '/api/projects/' . $project->getId());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);

        self::assertEquals('first one', $result['parentTitle']);
        self::assertEquals($project->getId(), $result['id']);
        self::assertIsArray($result['teams']);
        self::assertEquals([], $result['teams']);
        self::assertIsArray($result['metaFields']);
        self::assertEquals([], $result['metaFields']);
        self::assertEquals('first', $result['name']);
        self::assertEquals($customer->getId(), $result['customer']);
        self::assertEquals('2019-11-29', $result['orderDate']);
        self::assertEquals('2020-01-07', $result['start']);
        self::assertEquals('2021-03-23', $result['end']);
        self::assertEquals('2021-01-31', $result['lockedUntil']);
        self::assertEquals(0.0, $result['budget']);
        self::assertEquals(0, $result['timeBudget']);
        self::assertNull($result['budgetType']);
        self::assertNull($result['orderNumber']);
        self::assertNull($result['number']);
        self::assertNull($result['comment']);
        self::assertNull($result['color']);
        self::assertEquals('#2ECC40', $result['color-safe']);
        self::assertTrue($result['globalActivities']);
        self::assertTrue($result['billable']);
        self::assertTrue($result['visible']);
    }

    public function testNotFound(): void
    {
        $this->assertEntityNotFound(User::ROLE_USER, '/api/projects/' . PHP_INT_MAX);
    }

    public function testPostAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'customer' => 1,
            'orderDate' => '2018-04-17',
            'start' => '2019-02-01',
            'end' => '2020-02-08',
            'budget' => '999',
            'timeBudget' => '10,25',
            'budgetType' => 'month',
            'orderNumber' => '1234567890/WXYZ/SUBPROJECT/1234/CONTRACT/EMPLOYEE1',
            'number' => 'A-1234',
            'comment' => 'Awesome project since a short time',
            'invoiceText' => 'Some invoice text, pay now!',
            'color' => '#c0c0c0',
            'globalActivities' => true,
            'visible' => true,
            'billable' => true,
            'teams' => [1],
        ];
        $this->request($client, '/api/projects', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertEquals('Test', $result['parentTitle']);
        self::assertNotEmpty($result['id']);
        self::assertIsArray($result['teams']);
        self::assertEquals([['id' => 1, 'name' => 'Test team', 'color' => null, 'color-safe' => '#03A9F4']], $result['teams']);
        self::assertIsArray($result['metaFields']);
        self::assertEquals([], $result['metaFields']);
        self::assertEquals('foo', $result['name']);
        self::assertEquals(1, $result['customer']);
        self::assertEquals('2018-04-17', $result['orderDate']);
        self::assertEquals('2019-02-01', $result['start']);
        self::assertEquals('2020-02-08', $result['end']);
        self::assertEquals('999', $result['budget']);
        self::assertEquals('36900', $result['timeBudget']);
        self::assertEquals('month', $result['budgetType']);
        self::assertEquals('1234567890/WXYZ/SUBPROJECT/1234/CONTRACT/EMPLOYEE1', $result['orderNumber']);
        self::assertEquals('A-1234', $result['number']);
        self::assertEquals('Awesome project since a short time', $result['comment']);
        self::assertEquals('#c0c0c0', $result['color']);
        self::assertTrue($result['globalActivities']);
        self::assertTrue($result['billable']);
        self::assertTrue($result['visible']);
    }

    public function testPostActionWithOtherFields(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'customer' => 1,
            'globalActivities' => true,
            'billable' => 1,
            'visible' => '',
        ];
        $this->request($client, '/api/projects', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertNotEmpty($result['id']);
        self::assertEquals('foo', $result['name']);
        self::assertTrue($result['globalActivities']);
        self::assertTrue($result['billable']);
        self::assertTrue($result['visible']);
    }

    public function testPostActionWithOtherFieldsAndFalse(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'customer' => 1,
            'globalActivities' => false,
            'billable' => false,
            'visible' => false,
        ];
        $this->request($client, '/api/projects', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertNotEmpty($result['id']);
        self::assertEquals('foo', $result['name']);
        self::assertFalse($result['globalActivities']);
        self::assertFalse($result['billable']);
        self::assertFalse($result['visible']);
    }

    public function testPostActionWithOtherFields3(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'customer' => 1,
            'globalActivities' => true,
            'billable' => true,
            'visible' => true,
        ];
        $this->request($client, '/api/projects', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertNotEmpty($result['id']);
        self::assertEquals('foo', $result['name']);
        self::assertTrue($result['globalActivities']);
        self::assertTrue($result['billable']);
        self::assertTrue($result['visible']);
    }

    public function testPostActionWithLeastFields(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'customer' => 1
        ];
        $this->request($client, '/api/projects', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertNotEmpty($result['id']);
        self::assertEquals('foo', $result['name']);
        self::assertEquals('0003', $result['number']);
        self::assertTrue($result['billable']);
        self::assertTrue($result['visible']);
        self::assertNull($result['color']);
        self::assertNull($result['budgetType']);
        self::assertTrue($result['globalActivities']);
    }

    public function testPostActionWithInvalidUser(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $data = [
            'name' => 'foo',
            'customer' => 1,
            'visible' => true,
        ];
        $this->request($client, '/api/projects', 'POST', [], json_encode($data));
        $response = $client->getResponse();
        $this->assertApiResponseAccessDenied($response, 'User cannot create projects');
    }

    public function testPostActionWithInvalidData(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'customer' => 100,
            'xxxxx' => 'whoami',
            'visible' => true
        ];
        $this->request($client, '/api/projects', 'POST', [], json_encode($data));
        $response = $client->getResponse();
        $this->assertApiCallValidationError($response, ['customer'], true);
    }

    public function testPatchAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'comment' => '',
            'customer' => 1,
            'visible' => true,
            'budget' => '999',
            'timeBudget' => '7200',
        ];
        $this->request($client, '/api/projects/1', 'PATCH', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertNotEmpty($result['id']);
    }

    public function testPatchActionWithInvalidUser(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $data = [
            'name' => 'foo',
            'comment' => '',
            'customer' => 1,
            'visible' => true
        ];
        $this->request($client, '/api/projects/1', 'PATCH', [], json_encode($data));
        $response = $client->getResponse();
        $this->assertApiResponseAccessDenied($response, 'User cannot update project');
    }

    public function testPatchActionWithUnknownActivity(): void
    {
        $this->assertEntityNotFoundForPatch(User::ROLE_USER, '/api/projects/255', []);
    }

    public function testInvalidPatchAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'customer' => 255,
            'visible' => true
        ];
        $this->request($client, '/api/projects/1', 'PATCH', [], json_encode($data));

        $response = $client->getResponse();
        self::assertEquals(400, $response->getStatusCode());
        $this->assertApiCallValidationError($response, ['customer']);
    }

    public function testMetaActionThrowsNotFound(): void
    {
        $this->assertEntityNotFoundForPatch(User::ROLE_ADMIN, '/api/projects/42/meta', []);
    }

    public function testMetaActionThrowsExceptionOnMissingName(): void
    {
        $this->assertExceptionForPatchAction(User::ROLE_ADMIN, '/api/projects/1/meta', ['value' => 'X'], [
            'code' => Response::HTTP_BAD_REQUEST,
            'message' => 'Bad Request'
        ]);
    }

    public function testMetaActionThrowsExceptionOnNonScalarName(): void
    {
        $this->assertExceptionForPatchAction(User::ROLE_ADMIN, '/api/projects/1/meta', ['name' => ['X'], 'value' => 'X'], [
            'code' => Response::HTTP_BAD_REQUEST,
            'message' => 'Bad Request'
        ]);
    }

    public function testMetaActionThrowsExceptionOnMissingValue(): void
    {
        $this->assertExceptionForPatchAction(User::ROLE_ADMIN, '/api/projects/1/meta', ['name' => 'X'], [
            'code' => Response::HTTP_BAD_REQUEST,
            'message' => 'Bad Request'
        ]);
    }

    public function testMetaActionThrowsExceptionOnMissingMetafield(): void
    {
        $this->assertExceptionForPatchAction(User::ROLE_ADMIN, '/api/projects/1/meta', ['name' => 'X', 'value' => 'Y'], [
            'code' => Response::HTTP_NOT_FOUND,
            'message' => 'Not Found'
        ]);
    }

    public function testMetaAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        /** @var EventDispatcher $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addSubscriber(new ProjectTestMetaFieldSubscriberMock());

        $data = [
            'name' => 'metatestmock',
            'value' => 'another,testing,bar'
        ];
        $this->request($client, '/api/projects/1/meta', 'PATCH', [], json_encode($data));

        self::assertTrue($client->getResponse()->isSuccessful());

        $em = $this->getEntityManager();
        /** @var Project $project */
        $project = $em->getRepository(Project::class)->find(1);
        self::assertEquals('another,testing,bar', $project->getMetaField('metatestmock')->getValue());
    }

    public function testMetaActionValidatesConfiguredConstraints(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        /** @var EventDispatcher $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addSubscriber(new ProjectTestMetaFieldSubscriberMock());

        $data = [
            'name' => 'metatestmock',
            'value' => str_repeat('x', 201)
        ];
        $json = json_encode($data);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1/meta', 'PATCH', [], $json);

        $response = $client->getResponse();
        self::assertEquals(400, $response->getStatusCode());
        $this->assertApiCallValidationError($response, ['metatestmock']);
    }

    public function testMetaActionRejectsUnsafeUrl(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        /** @var EventDispatcher $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addSubscriber(new ProjectTestUrlMetaFieldSubscriberMock());

        $data = [
            'name' => 'homepage',
            'value' => 'javascript:alert(1)'
        ];
        $json = json_encode($data);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1/meta', 'PATCH', [], $json);

        $response = $client->getResponse();
        self::assertEquals(400, $response->getStatusCode());
        $this->assertApiCallValidationError($response, ['homepage']);

        $em = $this->getEntityManager();
        $em->clear();
        /** @var Project $project */
        $project = $em->getRepository(Project::class)->find(1);
        self::assertNull($project->getMetaField('homepage'));
    }

    public function testMetaActionRejectsNonScalarValue(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        /** @var EventDispatcher $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addSubscriber(new ProjectTestUrlMetaFieldSubscriberMock());

        $json = json_encode(['name' => 'homepage', 'value' => ['https://www.kimai.org']]);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1/meta', 'PATCH', [], $json);

        $response = $client->getResponse();
        self::assertEquals(400, $response->getStatusCode());
        $this->assertApiCallValidationError($response, ['homepage']);
    }

    public function testMetaActionAcceptsValidUrl(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        /** @var EventDispatcher $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addSubscriber(new ProjectTestUrlMetaFieldSubscriberMock());

        $data = [
            'name' => 'homepage',
            'value' => 'https://www.kimai.org'
        ];
        $json = json_encode($data);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1/meta', 'PATCH', [], $json);

        self::assertTrue($client->getResponse()->isSuccessful());

        $em = $this->getEntityManager();
        /** @var Project $project */
        $project = $em->getRepository(Project::class)->find(1);
        $meta = $project->getMetaField('homepage');
        self::assertNotNull($meta);
        self::assertEquals('https://www.kimai.org', $meta->getValue());
    }

    // ------------------------------- [DELETE] -------------------------------

    public function testDeleteIsSecure(): void
    {
        $this->assertUrlIsSecured('/api/projects/1', Request::METHOD_DELETE);
    }

    public function testDeleteActionWithUnknownTimesheet(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertNotFoundForDelete($client, '/api/projects/' . PHP_INT_MAX);
    }

    public function testDeleteEntityIsSecure(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/api/projects/1', Request::METHOD_DELETE);
    }

    public function testDeleteActionWithoutAuthorization(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $imports = $this->loadProjectTestData();

        $this->request($client, '/api/projects/' . $imports[2]->getId(), Request::METHOD_DELETE);

        $response = $client->getResponse();
        $this->assertApiResponseAccessDenied($response);
    }

    public function testDeleteAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $imports = $this->loadProjectTestData();
        $getUrl = '/api/projects/' . $imports[2]->getId();
        $this->assertAccessIsGranted($client, $getUrl);

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertNotEmpty($result['id']);
        self::assertIsNumeric($result['id']);
        $id = $result['id'];

        $this->request($client, '/api/projects/' . $id, Request::METHOD_DELETE);
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertEquals(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode());
        self::assertEmpty($client->getResponse()->getContent());

        $this->request($client, $getUrl);
        $this->assertApiException($client->getResponse(), [
            'code' => Response::HTTP_NOT_FOUND,
            'message' => 'Not Found'
        ]);
    }

    // ------------------------------- [COMMENTS] -------------------------------

    private function createComment(string $message = 'A project comment', bool $pinned = false, int $projectId = 1): ProjectComment
    {
        /** @var ProjectRepository $repository */
        $repository = $this->getEntityManager()->getRepository(Project::class);
        /** @var Project|null $project */
        $project = $repository->find($projectId);

        self::assertInstanceOf(Project::class, $project);

        $comment = new ProjectComment($project);
        $comment->setMessage($message);
        $comment->setPinned($pinned);
        $comment->setCreatedBy($this->getUserByRole(User::ROLE_ADMIN));

        $repository->saveComment($comment);

        return $comment;
    }

    public function testGetCommentsIsSecure(): void
    {
        $this->assertUrlIsSecured('/api/projects/1/comments');
    }

    public function testGetCommentsIsSecureForRole(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_USER, '/api/projects/1/comments');
    }

    public function testGetCommentsActionWithUnknownProject(): void
    {
        $this->assertEntityNotFound(User::ROLE_ADMIN, '/api/projects/' . PHP_INT_MAX . '/comments');
    }

    public function testGetCommentsAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $comment = $this->createComment('Visible comment', true);
        $this->request($client, '/api/projects/1/comments');
        self::assertTrue(
            $client->getResponse()->isSuccessful(),
            $client->getResponse()->getStatusCode() . ' ' . (string) $client->getResponse()->getContent()
        );

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertCount(1, $result);
        self::assertIsArray($result[0]);
        self::assertApiResponseTypeStructure('Comment', $result[0]);

        $first = $result[0];
        self::assertSame($comment->getId(), $first['id']);
        self::assertSame('Visible comment', $first['message']);
        self::assertTrue($first['pinned']);
        self::assertIsArray($first['createdBy']);
        self::assertSame($this->getAuthenticatedUserId(User::ROLE_ADMIN), $first['createdBy']['id']);
        self::assertSame(UserFixtures::USERNAME_ADMIN, $first['createdBy']['username']);
        self::assertIsString($first['createdAt']);
    }

    public function testPostCommentIsSecure(): void
    {
        $this->assertUrlIsSecured('/api/projects/1/comments', Request::METHOD_POST);
    }

    public function testPostCommentIsSecureForRole(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $json = json_encode(['message' => 'Denied']);
        self::assertIsString($json);

        $this->request($client, '/api/projects/1/comments', Request::METHOD_POST, [], $json);
        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testPostCommentActionWithUnknownProject(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertEntityNotFoundForPost($client, '/api/projects/' . PHP_INT_MAX . '/comments', ['message' => 'Missing project']);
    }

    public function testPostCommentActionWithInvalidData(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'unexpected' => 'field',
        ];

        $json = json_encode($data);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1/comments', Request::METHOD_POST, [], $json);

        $response = $client->getResponse();
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertApiCallValidationError($response, ['message'], true);
    }

    public function testPostCommentAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'message' => 'Created from API',
            'pinned' => true,
        ];

        $json = json_encode($data);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1/comments', 'POST', [], $json);
        self::assertTrue(
            $client->getResponse()->isSuccessful(),
            $client->getResponse()->getStatusCode() . ' ' . (string) $client->getResponse()->getContent()
        );

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertIsArray($result['createdBy']);
        self::assertIsInt($result['id']);
        self::assertNotEmpty($result['id']);
        self::assertSame('Created from API', $result['message']);
        self::assertTrue($result['pinned']);
        self::assertSame($this->getAuthenticatedUserId(User::ROLE_ADMIN), $result['createdBy']['id']);

        /** @var ProjectComment|null $comment */
        $comment = $this->getEntityManager()->getRepository(ProjectComment::class)->find($result['id']);
        self::assertInstanceOf(ProjectComment::class, $comment);
        self::assertSame('Created from API', $comment->getMessage());
        self::assertTrue($comment->isPinned());
    }

    public function testToggleCommentPinIsSecure(): void
    {
        $comment = $this->createComment('Secured pin');
        self::assertNotNull($comment->getId());

        self::ensureKernelShutdown();

        $client = self::createClient();
        $this->request($client, '/api/projects/1/comments/' . $comment->getId() . '/pin', Request::METHOD_PATCH);
        $this->assertApiException($client->getResponse(), [
            'code' => Response::HTTP_UNAUTHORIZED,
            'message' => 'Unauthorized'
        ]);
    }

    public function testToggleCommentPinIsSecureForRole(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $comment = $this->createComment('Cannot pin');
        self::assertNotNull($comment->getId());

        $this->request($client, '/api/projects/1/comments/' . $comment->getId() . '/pin', Request::METHOD_PATCH);
        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testToggleCommentPinActionWithUnknownProject(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $comment = $this->createComment('Pin me');
        self::assertNotNull($comment->getId());

        $this->request($client, '/api/projects/' . PHP_INT_MAX . '/comments/' . $comment->getId() . '/pin', Request::METHOD_PATCH);
        $this->assertApiException($client->getResponse(), [
            'code' => Response::HTTP_NOT_FOUND,
            'message' => 'Not Found'
        ]);
    }

    public function testToggleCommentPinActionWithUnknownComment(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->request($client, '/api/projects/1/comments/' . PHP_INT_MAX . '/pin', Request::METHOD_PATCH);
        $this->assertApiException($client->getResponse(), [
            'code' => Response::HTTP_NOT_FOUND,
            'message' => 'Not Found'
        ]);
    }

    public function testToggleCommentPinActionDeniesForeignComment(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        [, $project] = $this->loadProjectTestData();
        $projectId = $project->getId();
        self::assertNotNull($projectId);

        $comment = $this->createComment('Foreign comment', false, $projectId);
        self::assertNotNull($comment->getId());

        $this->request($client, '/api/projects/1/comments/' . $comment->getId() . '/pin', Request::METHOD_PATCH);
        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testToggleCommentPinAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $comment = $this->createComment('Toggle me');
        self::assertNotNull($comment->getId());

        $this->request($client, '/api/projects/1/comments/' . $comment->getId() . '/pin', Request::METHOD_PATCH);
        self::assertTrue(
            $client->getResponse()->isSuccessful(),
            $client->getResponse()->getStatusCode() . ' ' . (string) $client->getResponse()->getContent()
        );

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertSame($comment->getId(), $result['id']);
        self::assertSame('Toggle me', $result['message']);
        self::assertTrue($result['pinned']);

        /** @var ProjectComment|null $updated */
        $updated = $this->getEntityManager()->getRepository(ProjectComment::class)->find($comment->getId());
        self::assertInstanceOf(ProjectComment::class, $updated);
        self::assertTrue($updated->isPinned());
    }

    public function testDeleteCommentIsSecure(): void
    {
        $comment = $this->createComment('Secured delete');
        self::assertNotNull($comment->getId());

        self::ensureKernelShutdown();

        $client = self::createClient();
        $this->request($client, '/api/projects/1/comments/' . $comment->getId(), Request::METHOD_DELETE);
        $this->assertApiException($client->getResponse(), [
            'code' => Response::HTTP_UNAUTHORIZED,
            'message' => 'Unauthorized'
        ]);
    }

    public function testDeleteCommentIsSecureForRole(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $comment = $this->createComment('Cannot delete');
        self::assertNotNull($comment->getId());

        $this->request($client, '/api/projects/1/comments/' . $comment->getId(), Request::METHOD_DELETE);
        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testDeleteCommentActionWithUnknownProject(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $comment = $this->createComment('Delete me later');
        self::assertNotNull($comment->getId());

        $this->assertNotFoundForDelete($client, '/api/projects/' . PHP_INT_MAX . '/comments/' . $comment->getId());
    }

    public function testDeleteCommentActionWithUnknownComment(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertNotFoundForDelete($client, '/api/projects/1/comments/' . PHP_INT_MAX);
    }

    public function testDeleteCommentActionDeniesForeignComment(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        [, $project] = $this->loadProjectTestData();
        $projectId = $project->getId();
        self::assertNotNull($projectId);

        $comment = $this->createComment('Foreign comment', false, $projectId);
        self::assertNotNull($comment->getId());

        $this->request($client, '/api/projects/1/comments/' . $comment->getId(), Request::METHOD_DELETE);
        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testDeleteCommentAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $comment = $this->createComment('Delete me');
        self::assertNotNull($comment->getId());
        $commentId = $comment->getId();

        $this->request($client, '/api/projects/1/comments/' . $commentId, Request::METHOD_DELETE);
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode());
        self::assertEmpty($client->getResponse()->getContent());

        self::assertNull($this->getEntityManager()->getRepository(ProjectComment::class)->find($commentId));
    }

    /**
     * @group legacy
     */
    public function testPostDefaultTeamActionWasRemoved(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        // the endpoint was removed: it fails for an existing as well as for an unknown project
        foreach (['/api/projects/1/team', '/api/projects/' . PHP_INT_MAX . '/team'] as $url) {
            $this->request($client, $url, 'POST');
            $this->assertApiException($client->getResponse(), [
                'code' => Response::HTTP_GONE,
                'message' => 'This endpoint was removed, use "POST /api/teams/" instead.'
            ]);
        }
    }

    /**
     * @group legacy
     */
    public function testPostDefaultTeamActionWasRemovedForUserWithoutPermission(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        // the permission checks were removed as well, so every caller learns that the endpoint is gone
        $this->request($client, '/api/projects/1/team', 'POST');
        $this->assertApiException($client->getResponse(), [
            'code' => Response::HTTP_GONE,
            'message' => 'This endpoint was removed, use "POST /api/teams/" instead.'
        ]);
    }

    public function testDuplicateIsSecure(): void
    {
        $this->assertRequestIsSecured(self::createClient(), '/api/projects/1/duplicate', 'POST');
    }

    public function testDuplicateIsSecureForRole(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->request($client, '/api/projects/1/duplicate', 'POST');

        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    public function testDuplicateNotFound(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertEntityNotFoundForPost($client, '/api/projects/' . PHP_INT_MAX . '/duplicate');
    }

    public function testDuplicate(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $before = $this->getEntityManager()->getRepository(Project::class)->count([]);

        $this->request($client, '/api/projects/1/duplicate', 'POST');

        self::assertEquals(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertIsString($result['name']);
        self::assertStringEndsWith(' [COPY]', $result['name']);
        self::assertIsInt($result['id']);
        self::assertNotEquals(1, $result['id'], 'the copy has to be a new project');

        $this->getEntityManager()->clear();
        self::assertEquals($before + 1, $this->getEntityManager()->getRepository(Project::class)->count([]));
    }

    public function testDuplicateCopiesHiddenActivities(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $project = $this->getEntityManager()->getRepository(Project::class)->find(1);
        self::assertInstanceOf(Project::class, $project);

        /** @var ActivityRepository $activityRepository */
        $activityRepository = $this->getEntityManager()->getRepository(Activity::class);

        $visible = new Activity();
        $visible->setName('duplicate visible activity');
        $visible->setProject($project);
        $visible->setVisible(true);
        $activityRepository->saveActivity($visible);

        $hidden = new Activity();
        $hidden->setName('duplicate hidden activity');
        $hidden->setProject($project);
        $hidden->setVisible(false);
        $activityRepository->saveActivity($hidden);

        $this->request($client, '/api/projects/1/duplicate', 'POST');
        self::assertEquals(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertIsInt($result['id']);

        $this->getEntityManager()->clear();
        $copy = $this->getEntityManager()->getRepository(Project::class)->find($result['id']);
        self::assertInstanceOf(Project::class, $copy);

        /** @var ActivityRepository $activityRepository */
        $activityRepository = $this->getEntityManager()->getRepository(Activity::class);

        $query = new ActivityQuery();
        $query->addProject($copy);
        $query->setExcludeGlobals(true);
        $query->setVisibility(VisibilityInterface::SHOW_BOTH);

        $byName = [];
        foreach ($activityRepository->getActivitiesForQuery($query) as $activity) {
            $byName[$activity->getName()] = $activity->isVisible();
        }

        self::assertArrayHasKey('duplicate visible activity', $byName);
        self::assertTrue($byName['duplicate visible activity']);
        self::assertArrayHasKey('duplicate hidden activity', $byName);
        self::assertFalse($byName['duplicate hidden activity']);
    }

    public function testPostActionWithLockedUntil(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'locked project',
            'customer' => 1,
            'lockedUntil' => '2020-06-30',
            'visible' => true,
            'billable' => true,
        ];
        $json = json_encode($data);
        self::assertIsString($json);
        $this->request($client, '/api/projects', 'POST', [], $json);
        self::assertTrue($client->getResponse()->isSuccessful(), (string) $client->getResponse()->getContent());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('ProjectEntity', $result);
        self::assertEquals('2020-06-30', $result['lockedUntil']);

        // the entire lock day must be locked, the API stores the end of the day
        $em = $this->getEntityManager();
        $project = $em->getRepository(Project::class)->find($result['id']);
        self::assertInstanceOf(Project::class, $project);
        self::assertTrue($project->isLockedAtDate(new \DateTime('2020-06-30 23:00:00', new \DateTimeZone($project->getLockedUntil()?->getTimezone()->getName() ?? 'UTC'))));
        self::assertFalse($project->isLockedAtDate(new \DateTime('2020-07-01 00:00:00', new \DateTimeZone($project->getLockedUntil()?->getTimezone()->getName() ?? 'UTC'))));
    }

    public function testPatchActionSetsAndRemovesLockedUntil(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        // PATCH uses the HTML5 date-time format, just like "start" and "end"
        $json = json_encode(['lockedUntil' => '2020-06-30T00:00:00']);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1', 'PATCH', [], $json);
        self::assertTrue($client->getResponse()->isSuccessful(), (string) $client->getResponse()->getContent());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertEquals('2020-06-30', $result['lockedUntil']);

        // re-opening the period by removing the date
        $json = json_encode(['lockedUntil' => null]);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1', 'PATCH', [], $json);
        self::assertTrue($client->getResponse()->isSuccessful(), (string) $client->getResponse()->getContent());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertNull($result['lockedUntil']);

        $em = $this->getEntityManager();
        $em->clear();
        $project = $em->getRepository(Project::class)->find(1);
        self::assertInstanceOf(Project::class, $project);
        self::assertNull($project->getLockedUntil());
        self::assertFalse($project->isLockedAtDate(new \DateTime('2020-06-30 12:00:00')));
    }

    /**
     * @return \Generator<array{0: string, 1: string}>
     */
    public static function getLockedUntilTimezones(): \Generator
    {
        // [timezone of the acting user, value submitted in the HTML5 date-time format]
        yield ['Pacific/Kiritimati', '2026-08-06T00:00:00'];
        yield ['Pacific/Kiritimati', '2026-08-06T23:59:59'];
        yield ['Pacific/Kiritimati', '2026-08-06T12:34:56'];
        yield ['Pacific/Midway', '2026-08-06T00:00:00'];
        yield ['Pacific/Midway', '2026-08-06T23:59:59'];
        yield ['Europe/Vienna', '2026-08-06T23:59:59'];
        yield ['Asia/Tokyo', '2026-08-06T23:59:59'];
        yield ['UTC', '2026-08-06T23:59:59'];
    }

    /**
     * The lock date is a calendar day. Handing over a time of day - from any timezone -
     * must never move it to another day, neither in the database nor in the response.
     */
    #[DataProvider('getLockedUntilTimezones')]
    public function testLockedUntilKeepsTheDayWhenATimeIsSubmitted(string $timezone, string $value): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $em = $this->getEntityManager();
        $user = $em->getRepository(User::class)->findOneBy(['username' => UserFixtures::USERNAME_ADMIN]);
        self::assertInstanceOf(User::class, $user);
        $user->setPreferenceValue(UserPreference::TIMEZONE, $timezone);
        $em->persist($user);
        $em->flush();

        $json = json_encode(['lockedUntil' => $value]);
        self::assertIsString($json);
        $this->request($client, '/api/projects/1', 'PATCH', [], $json);
        self::assertTrue($client->getResponse()->isSuccessful(), (string) $client->getResponse()->getContent());

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertEquals('2026-08-06', $result['lockedUntil'], 'The API response shifted the day in ' . $timezone);

        $stored = $em->getConnection()->fetchOne('SELECT locked_until FROM kimai2_projects WHERE id = 1');
        self::assertEquals('2026-08-06', $stored, 'The stored day shifted in ' . $timezone);

        $em->clear();
        $project = $em->getRepository(Project::class)->find(1);
        self::assertInstanceOf(Project::class, $project);
        $zone = new \DateTimeZone($timezone);
        self::assertTrue($project->isLockedAtDate(new \DateTime('2026-08-06 00:00:00', $zone)), $timezone);
        self::assertTrue($project->isLockedAtDate(new \DateTime('2026-08-06 23:59:59', $zone)), $timezone);
        self::assertFalse($project->isLockedAtDate(new \DateTime('2026-08-07 00:00:00', $zone)), $timezone);
    }

    public function testProjectWithoutLockedUntilIsNull(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertAccessIsGranted($client, '/api/projects/1');

        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);

        self::assertIsArray($result);
        self::assertArrayHasKey('lockedUntil', $result);
        self::assertNull($result['lockedUntil']);
    }
}
