<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Voter;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\User;
use App\Voter\ActivityVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(ActivityVoter::class)]
class ActivityVoterTest extends AbstractVoterTestCase
{
    #[DataProvider('getTestData')]
    public function testVote(User $user, Activity|\stdClass|User|null $subject, string $attribute, int $result): void
    {
        $this->assertVote($user, $subject, $attribute, $result);
    }

    public function assertVote(User $user, $subject, $attribute, $result): void
    {
        $token = new UsernamePasswordToken($user, 'bar', $user->getRoles());
        $sut = $this->getVoter(ActivityVoter::class);

        self::assertEquals($result, $sut->vote($token, $subject, [$attribute]));
    }

    public static function getTestData(): \Iterator
    {
        $user0 = self::getUser(0, null);
        $user1 = self::getUser(1, User::ROLE_USER);
        $user2 = self::getUser(2, User::ROLE_TEAMLEAD);
        $user3 = self::getUser(3, User::ROLE_ADMIN);
        $user4 = self::getUser(4, User::ROLE_SUPER_ADMIN);

        $result = VoterInterface::ACCESS_GRANTED;
        foreach ([$user3, $user4] as $user) {
            yield [$user, new Activity(), 'view', $result];
            yield [$user, new Activity(), 'edit', $result];
            yield [$user, new Activity(), 'budget', $result];
            yield [$user, new Activity(), 'delete', $result];
        }

        foreach ([$user2] as $user) {
            yield [$user, new Activity(), 'view', $result];
        }

        $result = VoterInterface::ACCESS_DENIED;
        foreach ([$user0, $user1] as $user) {
            yield [$user, new Activity(), 'view', $result];
            yield [$user, new Activity(), 'edit', $result];
            yield [$user, new Activity(), 'budget', $result];
            yield [$user, new Activity(), 'delete', $result];
        }

        foreach ([$user2] as $user) {
            yield [$user, new Activity(), 'edit', $result];
            yield [$user, new Activity(), 'budget', $result];
            yield [$user, new Activity(), 'delete', $result];
        }

        $result = VoterInterface::ACCESS_ABSTAIN;
        foreach ([$user0, $user1, $user2] as $user) {
            yield [$user, new Activity(), 'view_activity', $result];
            yield [$user, new Activity(), 'edit_activity', $result];
            yield [$user, new Activity(), 'budget_activity', $result];
            yield [$user, new Activity(), 'delete_activity', $result];
            yield [$user, new \stdClass(), 'view', $result];
            yield [$user, null, 'edit', $result];
            yield [$user, $user, 'delete', $result];
        }
    }

    public function testTeamlead(): void
    {
        $team = new Team('foo');
        $user = new User();
        $user->addRole(User::ROLE_TEAMLEAD);
        $team->addTeamlead($user);

        $activity = new Activity();
        $project = new Project();
        $customer = new Customer('foo');
        $project->setCustomer($customer);
        $activity->setProject($project);
        $customer->addTeam($team);

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_GRANTED);

        $activity = new Activity();
        $project = new Project();
        $customer = new Customer('foo');
        $project->setCustomer($customer);
        $activity->setProject($project);
        $project->addTeam($team);

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_GRANTED);

        $activity = new Activity();
        $project = new Project();
        $customer = new Customer('foo');
        $project->setCustomer($customer);
        $activity->setProject($project);
        $activity->addTeam($team);

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_GRANTED);

        $activity = new Activity();

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamMember(): void
    {
        $team = new Team('foo');
        $user = new User();
        $user->addRole(User::ROLE_USER);
        $team->addTeamlead($user);

        $activity = new Activity();
        $project = new Project();
        $customer = new Customer('foo');
        $customer->addTeam($team);
        $project->setCustomer($customer);
        $activity->setProject($project);

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_GRANTED);

        $activity = new Activity();
        $team = new Team('foo');
        $user = new User();
        $user->addRole(User::ROLE_USER);
        $team->addUser($user);

        $project = new Project();
        $customer = new Customer('foo');
        $project->addTeam($team);
        $project->setCustomer($customer);
        $activity->setProject($project);

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_GRANTED);

        $activity = new Activity();
        $team = new Team('foo');
        $user = new User();
        $user->addRole(User::ROLE_USER);
        $team->addUser($user);

        $project = new Project();
        $customer = new Customer('foo');
        $activity->addTeam($team);
        $project->setCustomer($customer);
        $activity->setProject($project);

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_GRANTED);
    }

    public function testAccessGrantedWhenAllChainsHaveNoTeams(): void
    {
        $project = new Project();
        $project->setCustomer(new Customer('foo'));

        $activity = new Activity();
        $activity->setProject($project);

        $this->assertVote(new User(), $activity, 'access', VoterInterface::ACCESS_GRANTED);
    }

    public function testAccessGrantedWhenActivityHasNoProject(): void
    {
        // checkTeamAccessActivity() skips the project chain when activity->getProject() is null.
        $activity = new Activity();

        $this->assertVote(new User(), $activity, 'access', VoterInterface::ACCESS_GRANTED);
    }

    public function testAccessGrantedForCanSeeAllDataDespiteRestrictiveChain(): void
    {
        $customer = new Customer('foo');
        $customer->addTeam(new Team('customerTeam'));

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam(new Team('projectTeam'));

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('activityTeam'));

        $user = new User();
        $user->initCanSeeAllData(true);

        $this->assertVote($user, $activity, 'access', VoterInterface::ACCESS_GRANTED);
    }

    public function testAccessGrantedAsMemberOfFullChain(): void
    {
        $customerTeam = new Team('customerTeam');
        $customer = new Customer('foo');
        $customer->addTeam($customerTeam);

        $projectTeam = new Team('projectTeam');
        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($projectTeam);

        $activityTeam = new Team('activityTeam');
        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam($activityTeam);

        $user = new User();
        $customerTeam->addUser($user);
        $projectTeam->addUser($user);
        $activityTeam->addUser($user);

        $this->assertVote($user, $activity, 'access', VoterInterface::ACCESS_GRANTED);
    }

    public function testAccessDeniedWhenCustomerTeamBlocks(): void
    {
        $customer = new Customer('foo');
        $customer->addTeam(new Team('customerTeam'));

        $project = new Project();
        $project->setCustomer($customer);

        $activity = new Activity();
        $activity->setProject($project);

        $this->assertVote(new User(), $activity, 'access', VoterInterface::ACCESS_DENIED);
    }

    public function testAccessDeniedWhenProjectTeamBlocks(): void
    {
        $customerTeam = new Team('customerTeam');
        $customer = new Customer('foo');
        $customer->addTeam($customerTeam);

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam(new Team('projectTeam'));

        $activity = new Activity();
        $activity->setProject($project);

        $user = new User();
        $customerTeam->addUser($user);

        $this->assertVote($user, $activity, 'access', VoterInterface::ACCESS_DENIED);
    }

    public function testAccessDeniedWhenActivityTeamBlocks(): void
    {
        $customerTeam = new Team('customerTeam');
        $customer = new Customer('foo');
        $customer->addTeam($customerTeam);

        $projectTeam = new Team('projectTeam');
        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($projectTeam);

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('activityTeam'));

        $user = new User();
        $customerTeam->addUser($user);
        $projectTeam->addUser($user);

        $this->assertVote($user, $activity, 'access', VoterInterface::ACCESS_DENIED);
    }

    public function testAccessDeniedWhenActivityTeamsExistAndUserOnlyInUnrelatedTeam(): void
    {
        $project = new Project();
        $project->setCustomer(new Customer('foo'));

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('activityTeam'));

        $unrelated = new Team('unrelated');
        $user = new User();
        $unrelated->addUser($user);

        $this->assertVote($user, $activity, 'access', VoterInterface::ACCESS_DENIED);
    }

    /**
     * Regression test: the customer team restriction must be respected, even if the
     * teamlead's team is directly assigned to the project or activity.
     */
    public function testTeamleadDeniedWhenCustomerIsRestrictedToOtherTeam(): void
    {
        $ownTeam = new Team('own');
        $user = new User();
        $user->addRole(User::ROLE_TEAMLEAD);
        $ownTeam->addTeamlead($user);

        $customer = new Customer('foo');
        $customer->addTeam(new Team('other'));

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($ownTeam);

        $activity = new Activity();
        $activity->setProject($project);

        foreach (['edit', 'budget', 'time'] as $attribute) {
            $this->assertVote($user, $activity, $attribute, VoterInterface::ACCESS_DENIED);
        }

        $activity->addTeam($ownTeam);

        foreach (['edit', 'budget', 'time'] as $attribute) {
            $this->assertVote($user, $activity, $attribute, VoterInterface::ACCESS_DENIED);
        }
    }

    /**
     * Regression test: the project team restriction must be respected, even if the
     * teamlead's team is assigned to the customer.
     */
    public function testTeamleadDeniedWhenProjectIsRestrictedToOtherTeam(): void
    {
        $ownTeam = new Team('own');
        $user = new User();
        $user->addRole(User::ROLE_TEAMLEAD);
        $ownTeam->addTeamlead($user);

        $customer = new Customer('foo');
        $customer->addTeam($ownTeam);

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam(new Team('other'));

        $activity = new Activity();
        $activity->setProject($project);

        foreach (['edit', 'budget', 'time'] as $attribute) {
            $this->assertVote($user, $activity, $attribute, VoterInterface::ACCESS_DENIED);
        }
    }

    public function testTeamleadDeniedWhenActivityIsRestrictedToOtherTeam(): void
    {
        $ownTeam = new Team('own');
        $user = new User();
        $user->addRole(User::ROLE_TEAMLEAD);
        $ownTeam->addTeamlead($user);

        $customer = new Customer('foo');
        $customer->addTeam($ownTeam);

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($ownTeam);

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('other'));

        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_DENIED);
        $this->assertVote($user, $activity, 'budget', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamMemberDeniedWhenCustomerIsRestrictedToOtherTeam(): void
    {
        $ownTeam = new Team('own');
        $user = new User();
        $user->addRole(User::ROLE_USER);
        $ownTeam->addUser($user);

        $customer = new Customer('foo');
        $customer->addTeam(new Team('other'));

        $project = new Project();
        $project->setCustomer($customer);

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam($ownTeam);

        $this->assertVote($user, $activity, 'view', VoterInterface::ACCESS_DENIED);
        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamleadGrantedWhenMemberOfFullChainAndTeamleadOfOneLevel(): void
    {
        $customerTeam = new Team('customerTeam');
        $projectTeam = new Team('projectTeam');
        $activityTeam = new Team('activityTeam');
        $user = new User();
        $user->addRole(User::ROLE_TEAMLEAD);
        $customerTeam->addUser($user);
        $projectTeam->addUser($user);
        $activityTeam->addTeamlead($user);

        $customer = new Customer('foo');
        $customer->addTeam($customerTeam);

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($projectTeam);

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam($activityTeam);

        $this->assertVote($user, $activity, 'view', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($user, $activity, 'edit', VoterInterface::ACCESS_GRANTED);
    }

    public function testAccessDeniedForNonUserToken(): void
    {
        $activity = new Activity();
        $token = new UsernamePasswordToken(new InMemoryUser('anon', null), 'bar', []);
        $sut = $this->getVoter(ActivityVoter::class);

        self::assertSame(VoterInterface::ACCESS_DENIED, $sut->vote($token, $activity, ['access']));
    }
}
