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
use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\Team;
use App\Entity\User;
use App\Tests\DataFixtures\TeamFixtures;
use App\User\PermissionService;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
class TeamControllerTest extends APIControllerBaseTestCase
{
    /**
     * @return Team[]
     */
    protected function importTeamFixtures(): array
    {
        $fixture = new TeamFixtures();
        $fixture->setAmount(1);

        return $this->importFixture($fixture);
    }

    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/api/teams');
    }

    /**
     * @return array<int, array<int, string>>
     */
    public static function getRoleTestData(): array
    {
        return [
            [User::ROLE_USER],
            [User::ROLE_TEAMLEAD],
        ];
    }

    #[DataProvider('getRoleTestData')]
    public function testIsSecureForRole(string $role): void
    {
        $this->assertUrlIsSecuredForRole($role, '/api/teams');
    }

    public function testGetCollection(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->importTeamFixtures();
        $this->assertAccessIsGranted($client, '/api/teams');
        $result = json_decode($client->getResponse()->getContent(), true);

        self::assertIsArray($result);
        self::assertNotEmpty($result);
        self::assertEquals(2, \count($result));
        self::assertIsArray($result[0]);
        self::assertApiResponseTypeStructure('TeamCollection', $result[0]);
    }

    public function testGetCollectionWithoutPaginationReturnsAll(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $fixture = new TeamFixtures();
        $fixture->setAmount(59);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/api/teams');
        $response = $client->getResponse();
        self::assertFalse($response->headers->has('X-Page'));

        $content = $response->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertCount(60, $result);
    }

    public function testGetCollectionWithPagination(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $fixture = new TeamFixtures();
        $fixture->setAmount(11);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/api/teams');
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $all = json_decode($content, true);
        self::assertIsArray($all);
        self::assertCount(12, $all);

        $this->assertAccessIsGranted($client, '/api/teams', 'GET', ['page' => 2, 'size' => 5]);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        $this->assertPagination($client->getResponse(), 2, 5, 3, 12);
        self::assertEquals(array_column(\array_slice($all, 5, 5), 'id'), array_column($result, 'id'));
        self::assertIsArray($result[0]);
        self::assertApiResponseTypeStructure('TeamCollection', $result[0]);
    }

    public function testGetCollectionWithSizeOnly(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $fixture = new TeamFixtures();
        $fixture->setAmount(11);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/api/teams', 'GET', ['size' => 5]);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertCount(5, $result);
        $this->assertPagination($client->getResponse(), 1, 5, 3, 12);
    }

    public function testGetCollectionFailsWith404OnOutOfRangePage(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $fixture = new TeamFixtures();
        $fixture->setAmount(4);
        $this->importFixture($fixture);

        // the last page exists, the one after it does not
        $this->assertAccessIsGranted($client, '/api/teams', 'GET', ['size' => 2]);
        $lastPage = (int) $client->getResponse()->headers->get('X-Total-Pages');
        self::assertGreaterThan(0, $lastPage);
        $this->assertAccessIsGranted($client, '/api/teams', 'GET', ['page' => $lastPage, 'size' => 2]);
        $this->request($client, '/api/teams', 'GET', ['page' => $lastPage + 1, 'size' => 2]);
        $this->assertApiException($client->getResponse(), ['code' => Response::HTTP_NOT_FOUND, 'message' => 'Not Found']);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    #[DataProvider('getInvalidPaginationParameters')]
    public function testGetCollectionWithInvalidPagination(array $parameters): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertInvalidPaginationIsRejected($client, '/api/teams', $parameters);
    }

    /**
     * @param array<string, int> $parameters
     */
    #[DataProvider('getFallbackPaginationParameters')]
    public function testGetCollectionWithFallbackPagination(array $parameters, int $page, int $pageSize): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertPaginationFallback($client, '/api/teams', $parameters, $page, $pageSize);
    }

    /**
     * The paginated collection must apply the same permission filter as the unpaginated one.
     */
    public function testGetCollectionWithPaginationIsLimitedToLeadTeams(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $ownTeam = $this->prepareAttackerTeamleadWithEditTeam('PAGINATION', 'view_team');
        $teamlead = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);
        $superAdmin = $this->getUserByRole(User::ROLE_SUPER_ADMIN);

        $memberTeam = new Team('member team');
        $memberTeam->addUser($teamlead);
        $memberTeam->addTeamlead($superAdmin);
        $em->persist($memberTeam);
        $em->flush();

        $fixture = new TeamFixtures();
        $fixture->setAmount(5);
        $fixture->addUserToIgnore($teamlead);
        $this->importFixture($fixture);

        $this->assertAccessIsGranted($client, '/api/teams', 'GET', ['page' => 1, 'size' => 2]);
        $this->assertPagination($client->getResponse(), 1, 2, 1, 1);
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        $result = json_decode($content, true);
        self::assertIsArray($result);
        self::assertEquals([$ownTeam->getId()], array_column($result, 'id'));
    }

    public function testGetEntity(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $teams = $this->importTeamFixtures();
        $id = $teams[0]->getId();

        $this->assertAccessIsGranted($client, '/api/teams/' . $id);
        $result = json_decode($client->getResponse()->getContent(), true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
    }

    #[DataProvider('getRoleTestData')]
    public function testGetEntityIsSecureForRole(string $role): void
    {
        $client = $this->getClientForAuthenticatedUser($role);
        $teams = $this->importTeamFixtures();

        $this->request($client, '/api/teams/' . $teams[0]->getId());
        $this->assertApiResponseAccessDenied($client->getResponse());
    }

    /**
     * A teamlead who was granted view_team (but not view_all_data) may only read the teams he leads,
     * mirroring the filter of the collection: neither foreign teams nor teams he is a plain member of.
     */
    public function testGetEntityIsLimitedToLeadTeams(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $ownTeam = $this->prepareAttackerTeamleadWithEditTeam('GET', 'view_team');
        $teamlead = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);
        $superAdmin = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_USER);

        $memberTeam = new Team('member team');
        $memberTeam->addUser($teamlead);
        $memberTeam->addTeamlead($superAdmin);
        $em->persist($memberTeam);

        $foreignTeam = new Team('foreign team');
        $foreignTeam->addUser($user);
        $foreignTeam->addTeamlead($superAdmin);
        $em->persist($foreignTeam);
        $em->flush();

        $this->assertAccessIsGranted($client, '/api/teams/' . $ownTeam->getId());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertEquals($ownTeam->getId(), $result['id']);

        $this->request($client, '/api/teams/' . $memberTeam->getId());
        $this->assertApiResponseAccessDenied($client->getResponse());

        $this->request($client, '/api/teams/' . $foreignTeam->getId());
        $this->assertApiResponseAccessDenied($client->getResponse());

        // the collection must expose exactly the same team
        $this->assertAccessIsGranted($client, '/api/teams');
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertEquals([$ownTeam->getId()], array_column($result, 'id'));
    }

    public function testNotFound(): void
    {
        $this->assertEntityNotFound(User::ROLE_USER, '/api/teams/' . PHP_INT_MAX);
    }

    public function testDeleteActionWithUnknownTeam(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->assertNotFoundForDelete($client, '/api/teams/' . PHP_INT_MAX);
    }

    public function testPostAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1]
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertNotEmpty($result['id']);
    }

    public function testPostActionWithInvalidUser(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $data = [
            'name' => 'foo',
            'teamlead' => 1,
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        $response = $client->getResponse();
        $this->assertApiResponseAccessDenied($response, 'Access denied.');
    }

    public function testPostActionWithValidationErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => '',
            'members' => [
                ['user' => 9999, 'teamlead' => 1]
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));

        $response = $client->getResponse();
        self::assertEquals(400, $response->getStatusCode());
        $this->assertApiCallValidationError($response, ['name', 'members.0.user']);
    }

    public function testPatchAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);

        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => true],
                ['user' => 5, 'teamlead' => true],
            ]
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        $updateId = $result['id'];
        self::assertIsNumeric($updateId);

        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 2, 'teamlead' => true],
                ['user' => 1, 'teamlead' => false],
                ['user' => 4, 'teamlead' => true],
            ]
        ];

        $this->request($client, '/api/teams/' . $updateId, 'PATCH', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertNotEmpty($result['id']);
        self::assertIsArray($result['members']);
        self::assertCount(3, $result['members']);
        self::assertIsNumeric($updateId);

        $this->request($client, '/api/teams/' . $updateId);
        $result = json_decode($client->getResponse()->getContent(), true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['members']);
        self::assertCount(3, $result['members']);

        $membersByUser = [];
        foreach ($result['members'] as $member) {
            self::assertIsArray($member);
            self::assertIsArray($member['user']);
            self::assertIsInt($member['user']['id']);
            $membersByUser[$member['user']['id']] = $member;
        }

        self::assertArrayHasKey(2, $membersByUser);
        self::assertTrue($membersByUser[2]['teamlead']);
        self::assertEquals('john_user', $membersByUser[2]['user']['username']);

        self::assertArrayHasKey(1, $membersByUser);
        self::assertFalse($membersByUser[1]['teamlead']);
        self::assertEquals('clara_customer', $membersByUser[1]['user']['username']);

        self::assertArrayHasKey(4, $membersByUser);
        self::assertTrue($membersByUser[4]['teamlead']);
        self::assertEquals('tony_teamlead', $membersByUser[4]['user']['username']);
    }

    public function testPatchActionWithValidationErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        $data = [
            'name' => '1',
            'members' => [
                ['user' => 9999, 'teamlead' => 1],
            ],
        ];
        $this->request($client, '/api/teams/' . $result['id'], 'PATCH', [], json_encode($data));

        $response = $client->getResponse();
        self::assertEquals(400, $response->getStatusCode());
        $this->assertApiCallValidationError($response, ['name', 'members.0.user']);
    }

    public function testPatchActionCanReplaceTwoMembersWithOneWithoutConstraintViolation(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => true],
                ['user' => 5, 'teamlead' => false],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data, JSON_THROW_ON_ERROR));
        self::assertTrue($client->getResponse()->isSuccessful());

        $createdContent = $client->getResponse()->getContent();
        self::assertIsString($createdContent);
        $created = json_decode($createdContent, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        self::assertIsNumeric($created['id']);

        $teamId = (int) $created['id'];
        $payload = [
            'members' => [
                ['user' => 5, 'teamlead' => true],
            ],
        ];

        $this->request($client, '/api/teams/' . $teamId, 'PATCH', [], json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($client->getResponse()->isSuccessful());

        $patchedContent = $client->getResponse()->getContent();
        self::assertIsString($patchedContent);
        $patched = json_decode($patchedContent, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($patched);
        self::assertIsArray($patched['members']);
        self::assertCount(1, $patched['members']);
        self::assertIsArray($patched['members'][0]);
        self::assertIsArray($patched['members'][0]['user']);
        self::assertEquals(5, $patched['members'][0]['user']['id']);
        self::assertTrue($patched['members'][0]['teamlead']);

        $this->request($client, '/api/teams/' . $teamId);
        self::assertTrue($client->getResponse()->isSuccessful());

        $reloadedContent = $client->getResponse()->getContent();
        self::assertIsString($reloadedContent);
        $reloaded = json_decode($reloadedContent, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reloaded);
        self::assertIsArray($reloaded['members']);
        self::assertCount(1, $reloaded['members']);
        self::assertIsArray($reloaded['members'][0]);
        self::assertIsArray($reloaded['members'][0]['user']);
        self::assertEquals(5, $reloaded['members'][0]['user']['id']);
        self::assertTrue($reloaded['members'][0]['teamlead']);
    }

    public function testPatchActionWithDuplicateMembersUserDoesNotReuseUnrelatedMember(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => true],
                ['user' => 5, 'teamlead' => false],
                ['user' => 4, 'teamlead' => false],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data, JSON_THROW_ON_ERROR));
        self::assertTrue($client->getResponse()->isSuccessful());

        $createdContent = $client->getResponse()->getContent();
        self::assertIsString($createdContent);
        $created = json_decode($createdContent, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        self::assertIsNumeric($created['id']);

        $teamId = (int) $created['id'];
        $payload = [
            'members' => [
                ['user' => 1, 'teamlead' => true],
                ['user' => 1, 'teamlead' => false],
            ],
        ];

        $this->request($client, '/api/teams/' . $teamId, 'PATCH', [], json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($client->getResponse()->isSuccessful());

        $patchedContent = $client->getResponse()->getContent();
        self::assertIsString($patchedContent);
        $patched = json_decode($patchedContent, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($patched);
        self::assertIsArray($patched['members']);
        self::assertCount(1, $patched['members']);
        self::assertIsArray($patched['members'][0]);
        self::assertIsArray($patched['members'][0]['user']);
        self::assertEquals(1, $patched['members'][0]['user']['id']);
        self::assertTrue($patched['members'][0]['teamlead']);

        $this->request($client, '/api/teams/' . $teamId);
        self::assertTrue($client->getResponse()->isSuccessful());

        $reloadedContent = $client->getResponse()->getContent();
        self::assertIsString($reloadedContent);
        $reloaded = json_decode($reloadedContent, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reloaded);
        self::assertIsArray($reloaded['members']);
        self::assertCount(1, $reloaded['members']);
        self::assertIsArray($reloaded['members'][0]);
        self::assertIsArray($reloaded['members'][0]['user']);
        self::assertEquals(1, $reloaded['members'][0]['user']['id']);
    }

    public function testDeleteAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $teams = $this->importTeamFixtures();
        $id = $teams[0]->getId();
        $this->assertAccessIsGranted($client, '/api/teams/' . $id);
        $result = json_decode($client->getResponse()->getContent(), true);

        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertNotEmpty($result['id']);
        $id = $result['id'];
        self::assertIsNumeric($id);

        $this->request($client, '/api/teams/' . $id, 'DELETE');
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertEquals(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode());
        self::assertEmpty($client->getResponse()->getContent());
    }

    public function testPostMemberAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1]
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsArray($result['members']);
        self::assertCount(1, $result['members']);
        self::assertIsNumeric($result['id']);

        $this->request($client, '/api/teams/' . $result['id'] . '/members/2', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['members']);
        self::assertCount(2, $result['members']);
    }

    public function testPostMemberActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/999/members/999');

        //  user not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/' . $result['id'] . '/members/999');

        // add user
        $this->request($client, '/api/teams/' . $result['id'] . '/members/5', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());

        // cannot add existing member
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/members/5', 'POST');
    }

    public function testDeleteMemberAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['members']);
        self::assertCount(4, $result['members']);

        $this->request($client, '/api/teams/' . $result['id'] . '/members/2', 'DELETE');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['members']);
        self::assertCount(3, $result['members']);
    }

    public function testDeleteMemberActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertNotFoundForDelete($client, '/api/teams/999/members/999');

        //  user not found
        $this->assertNotFoundForDelete($client, '/api/teams/' . $result['id'] . '/members/999');

        // remove user
        $this->request($client, '/api/teams/' . $result['id'] . '/members/2', 'DELETE');
        self::assertTrue($client->getResponse()->isSuccessful());

        // cannot remove non-member
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/members/2', 'DELETE');

        // cannot remove teamlead
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/members/1', 'DELETE');
    }

    public function testPostCustomerAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['customers']);
        self::assertCount(0, $result['customers']);

        $this->request($client, '/api/teams/' . $result['id'] . '/customers/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['customers']);
        self::assertCount(1, $result['customers']);
        self::assertIsArray($result['customers'][0]);
        self::assertEquals(1, $result['customers'][0]['id']);
    }

    public function testPostCustomerActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/999/customers/999');

        //  customer not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/' . $result['id'] . '/customers/999');

        // add customer
        $this->request($client, '/api/teams/' . $result['id'] . '/customers/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['customers']);
        self::assertCount(1, $result['customers']);

        // cannot add existing customer
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/customers/1', 'POST');
    }

    public function testDeleteCustomerAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['customers']);
        self::assertCount(0, $result['customers']);

        // add customer
        $this->request($client, '/api/teams/' . $result['id'] . '/customers/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['customers']);
        self::assertCount(1, $result['customers']);

        $this->request($client, '/api/teams/' . $result['id'] . '/customers/1', 'DELETE');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['customers']);
        self::assertCount(0, $result['customers']);

        /** @var EntityManager $em */
        $em = $this->getEntityManager();
        $team = $em->getRepository(Team::class)->find($result['id']);
        self::assertInstanceOf(Team::class, $team);
        self::assertCount(0, $team->getCustomers());
    }

    public function testDeleteCustomerActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertNotFoundForDelete($client, '/api/teams/999/customers/999');

        //  customer not found
        $this->assertNotFoundForDelete($client, '/api/teams/' . $result['id'] . '/customers/999');

        // cannot remove customer
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/customers/1', 'DELETE');
    }

    public function testPostProjectAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['projects']);
        self::assertCount(0, $result['projects']);
        $this->request($client, '/api/teams/' . $result['id'] . '/projects/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['projects']);
        self::assertCount(1, $result['projects']);
        self::assertIsArray($result['projects'][0]);
        self::assertEquals(1, $result['projects'][0]['id']);
    }

    public function testPostProjectActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/999/projects/999');

        $this->request($client, '/api/teams/999/projects/999', 'POST');

        //  project not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/' . $result['id'] . '/projects/999');

        // add project
        $this->request($client, '/api/teams/' . $result['id'] . '/projects/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['projects']);
        self::assertCount(1, $result['projects']);

        // cannot add existing project
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/projects/1', 'POST');
    }

    public function testDeleteProjectAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['projects']);
        self::assertCount(0, $result['projects']);

        // add project
        $this->request($client, '/api/teams/' . $result['id'] . '/projects/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsArray($result['projects']);
        self::assertCount(1, $result['projects']);
        self::assertIsInt($result['id']);

        $this->request($client, '/api/teams/' . $result['id'] . '/projects/1', 'DELETE');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['projects']);
        self::assertCount(0, $result['projects']);

        /** @var EntityManager $em */
        $em = $this->getEntityManager();
        $team = $em->getRepository(Team::class)->find($result['id']);
        self::assertInstanceOf(Team::class, $team);
        self::assertCount(0, $team->getProjects());
    }

    public function testDeleteProjectActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertNotFoundForDelete($client, '/api/teams/999/projects/999');

        //  project not found
        $this->assertNotFoundForDelete($client, '/api/teams/' . $result['id'] . '/projects/999');

        // cannot remove project
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/projects/1', 'DELETE');
    }

    public function testPostActivityAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['activities']);
        self::assertCount(0, $result['activities']);
        $this->request($client, '/api/teams/' . $result['id'] . '/activities/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['activities']);
        self::assertCount(1, $result['activities']);
        self::assertIsArray($result['activities'][0]);
        self::assertEquals(1, $result['activities'][0]['id']);
    }

    public function testPostActivityActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/999/activities/999');

        //  activity not found
        $this->assertEntityNotFoundForPost($client, '/api/teams/' . $result['id'] . '/activities/999');

        // add activity
        $this->request($client, '/api/teams/' . $result['id'] . '/activities/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['activities']);
        self::assertCount(1, $result['activities']);

        // cannot add existing activity
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/activities/1', 'POST');
    }

    public function testDeleteActivityAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsArray($result['activities']);
        self::assertCount(0, $result['activities']);
        self::assertIsInt($result['id']);

        // add activity
        $this->request($client, '/api/teams/' . $result['id'] . '/activities/1', 'POST');
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);
        self::assertIsArray($result['activities']);
        self::assertCount(1, $result['activities']);

        $this->request($client, '/api/teams/' . $result['id'] . '/activities/1', 'DELETE');
        self::assertTrue($client->getResponse()->isSuccessful());

        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertApiResponseTypeStructure('TeamEntity', $result);
        self::assertIsArray($result['activities']);
        self::assertCount(0, $result['activities']);
    }

    public function testDeleteActivityActionErrors(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $data = [
            'name' => 'foo',
            'members' => [
                ['user' => 1, 'teamlead' => 1],
                ['user' => 2, 'teamlead' => 0],
                ['user' => 4, 'teamlead' => 0],
                ['user' => 5, 'teamlead' => 0],
            ],
        ];
        $this->request($client, '/api/teams', 'POST', [], json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        //  team not found
        $this->assertNotFoundForDelete($client, '/api/teams/999/activities/9999');

        //  activity not found
        $this->assertNotFoundForDelete($client, '/api/teams/' . $result['id'] . '/activities/9999');

        // cannot remove activity
        $this->assertBadRequest($client, '/api/teams/' . $result['id'] . '/activities/1', 'DELETE');
    }

    /**
     * Sets up tony_teamlead so that he has the `edit_team` permission via a
     * dedicated test role, and makes him the teamlead of a fresh team.
     *
     * This simulates an installation that lets teamleads manage their own
     * teams. The permission is routed through PermissionService so the shared
     * cache is invalidated and the request kernel sees the new permission.
     *
     * @return Team the team the attacker is teamlead of
     */
    private function prepareAttackerTeamleadWithEditTeam(string $suffix, string $permission = 'edit_team'): Team
    {
        $em = $this->getEntityManager();

        $roleName = 'TEST_' . strtoupper($permission) . '_' . $suffix;
        $role = (new Role())->setName($roleName);
        $permission = (new RolePermission())->setRole($role)->setPermission($permission)->setAllowed(true);
        $em->persist($role);
        $p = self::getContainer()->get(PermissionService::class);
        self::assertInstanceOf(PermissionService::class, $p);
        $p->saveRolePermission($permission);

        $attacker = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);
        $attacker->addRole($roleName);
        $em->persist($attacker);

        $attackerTeam = new Team('GHSA-xv4r attacker team ' . $suffix);
        $attackerTeam->addTeamlead($attacker);
        $em->persist($attackerTeam);

        $em->flush();

        return $attackerTeam;
    }

    /**
     * Regression test for GHSA-gmm9-hfxg-7v29 (postCustomerAction variant).
     *
     * A teamlead may have edit_team and view access to a customer through one
     * team, but must not grant another team access without permissions_customer.
     */
    public function testPostCustomerActionRequiresCustomerPermissions(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_GMM9_CUSTOMER');
        $attacker = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);

        $visibilityTeam = new Team('GHSA-gmm9 visibility team customer');
        $visibilityTeam->addTeamlead($attacker);
        $em->persist($visibilityTeam);

        $customer = new Customer('GHSA-gmm9 customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $visibilityTeam->addCustomer($customer);
        $em->persist($customer);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $customerId = $customer->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($customerId);

        $this->request($client, '/api/teams/' . $teamId . '/customers/' . $customerId, 'POST');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloadedTeam = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloadedTeam);
        $reloadedCustomer = $em->getRepository(Customer::class)->find($customerId);
        self::assertInstanceOf(Customer::class, $reloadedCustomer);
        self::assertFalse($reloadedTeam->hasCustomer($reloadedCustomer));
    }

    /**
     * Regression test for GHSA-gmm9-hfxg-7v29 (postProjectAction variant).
     *
     * A teamlead may have edit_team and view access to a project through one
     * team, but must not grant another team access without permissions_project.
     */
    public function testPostProjectActionRequiresProjectPermissions(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_GMM9_PROJECT');
        $attacker = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);

        $visibilityTeam = new Team('GHSA-gmm9 visibility team project');
        $visibilityTeam->addTeamlead($attacker);
        $em->persist($visibilityTeam);

        $customer = new Customer('GHSA-gmm9 project customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-gmm9 project');
        $project->setCustomer($customer);
        $visibilityTeam->addProject($project);
        $em->persist($project);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $projectId = $project->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($projectId);

        $this->request($client, '/api/teams/' . $teamId . '/projects/' . $projectId, 'POST');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloadedTeam = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloadedTeam);
        $reloadedProject = $em->getRepository(Project::class)->find($projectId);
        self::assertInstanceOf(Project::class, $reloadedProject);
        self::assertFalse($reloadedTeam->hasProject($reloadedProject));
    }

    /**
     * Regression test for GHSA-gmm9-hfxg-7v29 (postActivityAction variant).
     *
     * A teamlead may have edit_team and view access to an activity through one
     * team, but must not grant another team access without permissions_activity.
     */
    public function testPostActivityActionRequiresActivityPermissions(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_GMM9_ACTIVITY');
        $attacker = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);

        $visibilityTeam = new Team('GHSA-gmm9 visibility team activity');
        $visibilityTeam->addTeamlead($attacker);
        $em->persist($visibilityTeam);

        $customer = new Customer('GHSA-gmm9 activity customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-gmm9 activity project');
        $project->setCustomer($customer);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('GHSA-gmm9 activity');
        $activity->setProject($project);
        $visibilityTeam->addActivity($activity);
        $em->persist($activity);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $activityId = $activity->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($activityId);

        $this->request($client, '/api/teams/' . $teamId . '/activities/' . $activityId, 'POST');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloadedTeam = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloadedTeam);
        $reloadedActivity = $em->getRepository(Activity::class)->find($activityId);
        self::assertInstanceOf(Activity::class, $reloadedActivity);
        self::assertFalse($reloadedTeam->hasActivity($reloadedActivity));
    }

    /**
     * A teamlead with edit_team must not be able to strip their team's access
     * to a customer without holding `permissions_customer`.
     */
    public function testDeleteCustomerActionRequiresCustomerPermissions(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_GMM9_DELETE_CUSTOMER');

        // an admin granted the team access to this customer before
        $customer = new Customer('GHSA-gmm9 revoke customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $attackerTeam->addCustomer($customer);
        $em->persist($customer);

        // a second customer that was never assigned, to verify that the permission
        // check runs before the "is it assigned?" check and does not leak that state
        $unassigned = new Customer('GHSA-gmm9 unassigned customer');
        $unassigned->setCountry('DE');
        $unassigned->setTimezone('Europe/Berlin');
        $em->persist($unassigned);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $customerId = $customer->getId();
        $unassignedId = $unassigned->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($customerId);
        self::assertIsInt($unassignedId);

        $this->request($client, '/api/teams/' . $teamId . '/customers/' . $customerId, 'DELETE');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $this->request($client, '/api/teams/' . $teamId . '/customers/' . $unassignedId, 'DELETE');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloadedTeam = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloadedTeam);
        $reloadedCustomer = $em->getRepository(Customer::class)->find($customerId);
        self::assertInstanceOf(Customer::class, $reloadedCustomer);
        self::assertTrue(
            $reloadedTeam->hasCustomer($reloadedCustomer),
            'The customer must still be assigned to the team after the denied revoke.'
        );
    }

    /**
     * A teamlead with edit_team must not be able to strip their team's access
     * to a project without holding `permissions_project`.
     */
    public function testDeleteProjectActionRequiresProjectPermissions(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_GMM9_DELETE_PROJECT');

        $customer = new Customer('GHSA-gmm9 revoke project customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-gmm9 revoke project');
        $project->setCustomer($customer);
        $attackerTeam->addProject($project);
        $em->persist($project);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $projectId = $project->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($projectId);

        $this->request($client, '/api/teams/' . $teamId . '/projects/' . $projectId, 'DELETE');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloadedTeam = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloadedTeam);
        $reloadedProject = $em->getRepository(Project::class)->find($projectId);
        self::assertInstanceOf(Project::class, $reloadedProject);
        self::assertTrue(
            $reloadedTeam->hasProject($reloadedProject),
            'The project must still be assigned to the team after the denied revoke.'
        );
    }

    /**
     * A teamlead with edit_team must not be able to strip their team's access
     * to an activity without holding `permissions_activity`.
     */
    public function testDeleteActivityActionRequiresActivityPermissions(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_GMM9_DELETE_ACTIVITY');

        $customer = new Customer('GHSA-gmm9 revoke activity customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-gmm9 revoke activity project');
        $project->setCustomer($customer);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('GHSA-gmm9 revoke activity');
        $activity->setProject($project);
        $attackerTeam->addActivity($activity);
        $em->persist($activity);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $activityId = $activity->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($activityId);

        $this->request($client, '/api/teams/' . $teamId . '/activities/' . $activityId, 'DELETE');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloadedTeam = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloadedTeam);
        $reloadedActivity = $em->getRepository(Activity::class)->find($activityId);
        self::assertInstanceOf(Activity::class, $reloadedActivity);
        self::assertTrue(
            $reloadedTeam->hasActivity($reloadedActivity),
            'The activity must still be assigned to the team after the denied revoke.'
        );
    }

    /**
     * Regression test for GHSA-xv4r-4885-gwpg.
     *
     * A teamlead with edit_team permission must not be able to add a user
     * that falls outside their authorized management scope by calling the
     * member-assignment API directly. The frontend hides those users; the
     * backend has to enforce the same boundary.
     */
    public function testPostMemberActionDeniesUserOutsideTeamleadScope(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_XV4R_MEMBER');

        // target user is in a separate team that the attacker has no role in,
        // and the target is not a "regular-user-only without any teams" (which
        // would otherwise be visible to any teamlead).
        $target = $this->getUserByName(UserFixtures::USERNAME_USER);
        $isolatedTeam = new Team('GHSA-xv4r isolated team');
        $isolatedTeam->addUser($target);
        $isolatedTeam->addTeamlead($this->getUserByRole(User::ROLE_SUPER_ADMIN));
        $em->persist($isolatedTeam);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $targetId = $target->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($targetId);

        $this->request($client, '/api/teams/' . $teamId . '/members/' . $targetId, 'POST');
        $this->assertApiResponseAccessDenied($client->getResponse());

        // verify the relation was NOT persisted
        $em->clear();
        $reloaded = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloaded);
        self::assertFalse($reloaded->hasUser($target));
    }

    /**
     * Regression test for GHSA-xv4r-4885-gwpg.
     *
     * The teamlead must not be able to attach an activity that they cannot
     * view in the first place, even when they may edit the team.
     */
    public function testPostActivityActionDeniesActivityOutsideTeamleadScope(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_XV4R_ACTIVITY');

        // activity is created without any team relation that the attacker is part of
        $customer = new Customer('GHSA-xv4r activity customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-xv4r activity project');
        $project->setCustomer($customer);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('GHSA-xv4r out-of-scope activity');
        $activity->setProject($project);
        $em->persist($activity);

        $em->flush();

        $teamId = $attackerTeam->getId();
        $activityId = $activity->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($activityId);

        $this->request($client, '/api/teams/' . $teamId . '/activities/' . $activityId, 'POST');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloaded = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloaded);
        $reloadedActivity = $em->getRepository(Activity::class)->find($activityId);
        self::assertInstanceOf(Activity::class, $reloadedActivity);
        self::assertFalse($reloaded->hasActivity($reloadedActivity));
    }

    /**
     * Regression test for GHSA-xv4r-4885-gwpg (postCustomerAction variant).
     *
     * A teamlead with edit_team permission must not be able to grant their
     * team access to a customer that they cannot view themselves. The bug
     * pattern is identical to the postActivityAction variant.
     */
    public function testPostCustomerActionDeniesCustomerOutsideTeamleadScope(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_XV4R_CUSTOMER');

        // customer has no team relation to the attacker -> attacker has no view permission on it
        $customer = new Customer('GHSA-xv4r out-of-scope customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $customerId = $customer->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($customerId);

        $this->request($client, '/api/teams/' . $teamId . '/customers/' . $customerId, 'POST');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloaded = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloaded);
        $reloadedCustomer = $em->getRepository(Customer::class)->find($customerId);
        self::assertInstanceOf(Customer::class, $reloadedCustomer);
        self::assertFalse($reloaded->hasCustomer($reloadedCustomer));
    }

    /**
     * Regression test for GHSA-xv4r-4885-gwpg (postProjectAction variant).
     *
     * A teamlead with edit_team permission must not be able to grant their
     * team access to a project that they cannot view themselves.
     */
    public function testPostProjectActionDeniesProjectOutsideTeamleadScope(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_XV4R_PROJECT');

        $customer = new Customer('GHSA-xv4r project customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-xv4r out-of-scope project');
        $project->setCustomer($customer);
        $em->persist($project);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $projectId = $project->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($projectId);

        $this->request($client, '/api/teams/' . $teamId . '/projects/' . $projectId, 'POST');
        $this->assertApiResponseAccessDenied($client->getResponse());

        $em->clear();
        $reloaded = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloaded);
        $reloadedProject = $em->getRepository(Project::class)->find($projectId);
        self::assertInstanceOf(Project::class, $reloadedProject);
        self::assertFalse($reloaded->hasProject($reloadedProject));
    }

    /**
     * Regression test for GHSA-xv4r-4885-gwpg (patchAction variant).
     *
     * The PATCH /api/teams/{id} endpoint takes a `members` array and replaces
     * the team's membership. A teamlead with edit_team permission must not be
     * able to attach an out-of-scope user this way.
     */
    public function testPatchActionDeniesAddingOutOfScopeMember(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        $attackerTeam = $this->prepareAttackerTeamleadWithEditTeam('GHSA_XV4R_PATCH');

        $attacker = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);
        $attackerId = $attacker->getId();
        self::assertIsInt($attackerId);

        // target user kept out of attacker's reach
        $target = $this->getUserByName(UserFixtures::USERNAME_USER);
        $isolatedTeam = new Team('GHSA-xv4r isolated team patch');
        $isolatedTeam->addUser($target);
        $isolatedTeam->addTeamlead($this->getUserByRole(User::ROLE_SUPER_ADMIN));
        $em->persist($isolatedTeam);
        $em->flush();

        $teamId = $attackerTeam->getId();
        $targetId = $target->getId();
        self::assertIsInt($teamId);
        self::assertIsInt($targetId);

        $payload = [
            'name' => 'GHSA-xv4r patch team',
            'members' => [
                ['user' => $attackerId, 'teamlead' => true],
                ['user' => $targetId, 'teamlead' => false],
            ],
        ];

        $this->request($client, '/api/teams/' . $teamId, 'PATCH', [], json_encode($payload));

        $response = $client->getResponse();
        // either a hard 403 or a validation rejection of the members field is acceptable;
        // any 2xx that ends with the target attached to the team is the security failure.
        self::assertFalse(
            $response->isSuccessful() && str_contains((string) $response->getContent(), '"id"'),
            'PATCH /api/teams must not silently attach an out-of-scope user via the members array.'
        );

        $em->clear();
        $reloaded = $em->getRepository(Team::class)->find($teamId);
        self::assertInstanceOf(Team::class, $reloaded);
        self::assertFalse(
            $reloaded->hasUser($target),
            'Out-of-scope user must not have been added to the team via PATCH.'
        );
    }

    /**
     * Regression test for GHSA-xv4r-4885-gwpg (postAction variant).
     *
     * The POST /api/teams endpoint accepts a `members` array. A user whose
     * role grants `create_team` but not `view_all_data` must not be able to
     * create a team with members they cannot manage. This covers the
     * non-admin "team creator" role configuration.
     */
    public function testPostActionDeniesCreatingTeamWithOutOfScopeMember(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();

        // grant create_team to a custom role and attach it to tony_teamlead
        $roleName = 'TEST_CREATE_TEAM_GHSA_XV4R';
        $role = (new Role())->setName($roleName);
        $permission = (new RolePermission())->setRole($role)->setPermission('create_team')->setAllowed(true);
        $em->persist($role);
        $p = self::getContainer()->get(PermissionService::class);
        self::assertInstanceOf(PermissionService::class, $p);
        $p->saveRolePermission($permission);

        $attacker = $this->getUserByName(UserFixtures::USERNAME_TEAMLEAD);
        $attacker->addRole($roleName);
        $em->persist($attacker);

        $attackerId = $attacker->getId();
        self::assertIsInt($attackerId);

        // target user is unreachable for the attacker
        $target = $this->getUserByName(UserFixtures::USERNAME_USER);
        $isolatedTeam = new Team('GHSA-xv4r isolated team create');
        $isolatedTeam->addUser($target);
        $isolatedTeam->addTeamlead($this->getUserByRole(User::ROLE_SUPER_ADMIN));
        $em->persist($isolatedTeam);
        $em->flush();

        $targetId = $target->getId();
        self::assertIsInt($targetId);

        $payload = [
            'name' => 'GHSA-xv4r created team',
            'members' => [
                ['user' => $attackerId, 'teamlead' => true],
                ['user' => $targetId, 'teamlead' => false],
            ],
        ];

        $this->request($client, '/api/teams', 'POST', [], json_encode($payload));

        $response = $client->getResponse();
        $body = (string) $response->getContent();

        // success body would contain the new id and the target as a member -> security failure
        if ($response->isSuccessful()) {
            $decoded = json_decode($body, true);
            self::assertIsArray($decoded);
            $memberIds = [];
            if (\is_array($decoded['members'] ?? null)) {
                foreach ($decoded['members'] as $entry) {
                    if (\is_array($entry) && \is_array($entry['user'] ?? null) && isset($entry['user']['id'])) {
                        $memberIds[] = $entry['user']['id'];
                    }
                }
            }
            self::assertNotContains(
                $targetId,
                $memberIds,
                'POST /api/teams must not silently accept an out-of-scope user in the members array.'
            );
        }
    }

    public function testWriteActionsRequireFullAuthentication(): void
    {
        $client = $this->getClientWithRememberedSession(UserFixtures::USERNAME_ADMIN);
        $teams = $this->importTeamFixtures();
        $id = $teams[0]->getId();
        self::assertNotNull($id);
        $members = \count($teams[0]->getMembers());

        // reading is still allowed, the frontend uses it with remembered sessions
        $this->assertAccessIsGranted($client, '/api/teams/' . $id);

        $data = ['name' => 'remembered', 'members' => [['user' => 2, 'teamlead' => 1]]];
        $this->assertRequiresFullAuthentication($client, '/api/teams', 'POST', (string) json_encode($data));
        $this->assertRequiresFullAuthentication($client, '/api/teams/' . $id, 'PATCH', (string) json_encode(['name' => 'remembered']));
        $this->assertRequiresFullAuthentication($client, '/api/teams/' . $id . '/members/1', 'POST');
        $this->assertRequiresFullAuthentication($client, '/api/teams/' . $id . '/members/1', 'DELETE');
        $this->assertRequiresFullAuthentication($client, '/api/teams/' . $id, 'DELETE');

        $em = $this->getEntityManager();
        $em->clear();
        self::assertSame(0, $em->getRepository(Team::class)->count(['name' => 'remembered']));
        $team = $em->getRepository(Team::class)->find($id);
        self::assertInstanceOf(Team::class, $team, 'the team must not be deleted');
        self::assertCount($members, $team->getMembers());
    }

    public function testWriteActionsWithFullSession(): void
    {
        $client = $this->getClientWithFullSession(UserFixtures::USERNAME_ADMIN);
        $data = ['name' => 'full-session', 'members' => [['user' => 2, 'teamlead' => 1]]];

        $this->requestFromFrontend($client, '/api/teams', 'POST', [], (string) json_encode($data));
        self::assertTrue($client->getResponse()->isSuccessful());
        $result = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($result);
        self::assertIsNumeric($result['id']);

        $this->requestFromFrontend($client, '/api/teams/' . $result['id'], 'DELETE');
        self::assertEquals(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode());
    }

    public function testAssignmentActionsRequireFullAuthentication(): void
    {
        $client = $this->getClientWithRememberedSession(UserFixtures::USERNAME_ADMIN);

        $fixture = new TeamFixtures();
        $fixture->setAmount(2);
        $fixture->setAddCustomer(false);
        /** @var array<Team> $teams */
        $teams = $this->importFixture($fixture);
        $em = $this->getEntityManager();

        $customer = $em->getRepository(Customer::class)->find(1);
        $project = $em->getRepository(Project::class)->find(1);
        $activity = $em->getRepository(Activity::class)->find(1);
        self::assertInstanceOf(Customer::class, $customer);
        self::assertInstanceOf(Project::class, $project);
        self::assertInstanceOf(Activity::class, $activity);

        // the first team has no assignments (to add), the second has all of them (to remove)
        $teams[1]->addCustomer($customer);
        $teams[1]->addProject($project);
        $teams[1]->addActivity($activity);
        $em->persist($teams[1]);
        $em->flush();

        $empty = $teams[0]->getId();
        $assigned = $teams[1]->getId();

        foreach (['customers', 'projects', 'activities'] as $type) {
            $this->assertRequiresFullAuthentication($client, '/api/teams/' . $empty . '/' . $type . '/1', 'POST');
            $this->assertRequiresFullAuthentication($client, '/api/teams/' . $assigned . '/' . $type . '/1', 'DELETE');
        }

        $em->clear();
        $team = $em->getRepository(Team::class)->find($empty);
        self::assertInstanceOf(Team::class, $team);
        self::assertCount(0, iterator_to_array($team->getCustomers()));
        self::assertCount(0, iterator_to_array($team->getProjects()));
        self::assertCount(0, iterator_to_array($team->getActivities()));

        $team = $em->getRepository(Team::class)->find($assigned);
        self::assertInstanceOf(Team::class, $team);
        self::assertCount(1, iterator_to_array($team->getCustomers()));
        self::assertCount(1, iterator_to_array($team->getProjects()));
        self::assertCount(1, iterator_to_array($team->getActivities()));
    }
}
