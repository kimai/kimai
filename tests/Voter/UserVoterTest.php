<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Voter;

use App\Entity\InvoiceTemplate;
use App\Entity\Team;
use App\Entity\User;
use App\Voter\UserVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

#[CoversClass(UserVoter::class)]
class UserVoterTest extends AbstractVoterTestCase
{
    private const HIERARCHY_GUARDED_ATTRIBUTES = ['roles', 'password', 'api-token', 'edit'];

    #[DataProvider('getTestData')]
    public function testVote(User $user, User|InvoiceTemplate|\stdClass|null $subject, string $attribute, int $result): void
    {
        $token = new UsernamePasswordToken($user, 'bar', $user->getRoles());
        $sut = $this->getVoter(UserVoter::class);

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
        foreach ([$user1, $user2, $user3] as $user) {
            yield [$user4, $user, 'view', $result];
            yield [$user4, $user, 'edit', $result];
            yield [$user4, $user, 'password', $result];
            yield [$user4, $user, 'roles', $result];
            yield [$user4, $user, 'preferences', $result];
            yield [$user4, $user, 'api-token', $result];
        }

        foreach ([$user1, $user2, $user3] as $user) {
            yield [$user4, $user, 'delete', $result];
        }

        foreach ([$user1, $user2, $user3, $user4] as $user) {
            yield [$user, $user, 'view', $result];
            yield [$user, $user, 'edit', $result];
            yield [$user, $user, 'password', $result];
            yield [$user, $user, 'preferences', $result];
            yield [$user, $user, 'api-token', $result];
        }

        $result = VoterInterface::ACCESS_DENIED;
        foreach ([$user0, $user1, $user2] as $user) {
            yield [$user, $user, 'roles', $result];
            yield [$user3, $user, 'roles', $result];
            yield [$user, $user3, 'view', $result];
            yield [$user, $user3, 'edit', $result];
            yield [$user, $user3, 'delete', $result];
            yield [$user, $user4, 'view', $result];
            yield [$user, $user4, 'edit', $result];
            yield [$user, $user4, 'delete', $result];
            yield [$user, $user4, 'hourly-rate', $result];
            yield [$user, $user4, 'hourly-rate', $result];
        }

        $result = VoterInterface::ACCESS_ABSTAIN;
        foreach ([$user0, $user1, $user2] as $user) {
            yield [$user, new InvoiceTemplate(), 'view', $result];
            yield [$user, new InvoiceTemplate(), 'edit', $result];
            yield [$user, new InvoiceTemplate(), 'delete', $result];
            yield [$user, new \stdClass(), 'view', $result];
            yield [$user, null, 'edit', $result];
            yield [$user, null, 'delete', $result];
        }
    }

    #[DataProvider('getTestDataForAuthType')]
    public function testPasswordIsDeniedForNonInternalUser(string $authType, int $result): void
    {
        $user = new User();
        $user->setUserIdentifier('admin');
        $user->addRole('ROLE_SUPER_ADMIN');

        $subject = new User();
        $subject->setUserIdentifier('foo');
        $subject->addRole('ROLE_USER');
        $subject->setAuth($authType);

        $this->testVote($user, $subject, 'password', $result);
    }

    public static function getTestDataForAuthType()
    {
        return [
          [User::AUTH_LDAP, VoterInterface::ACCESS_DENIED],
          [User::AUTH_INTERNAL, VoterInterface::ACCESS_GRANTED],
          [User::AUTH_SAML, VoterInterface::ACCESS_DENIED],
        ];
    }

    public function testViewTeamMember(): void
    {
        $userMock = $this->createMock(User::class);
        $userMock->method('getId')->willReturn(1);
        $user = new User();
        $token = new UsernamePasswordToken($user, 'bar', $user->getRoles());
        $sut = $this->getVoter(UserVoter::class);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $sut->vote($token, $user, ['view_team_member']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $sut->vote($token, $userMock, ['view_team_member']));
    }

    /**
     * Even with the "<attribute>_other_profile" role permission, access to another user's
     * profile must additionally pass the team-membership check in
     * RolePermissionManager::checkUserAccess().
     */
    public function testOtherProfileRequiresTeamRelation(): void
    {
        $teamlead = self::getUser(10, User::ROLE_TEAMLEAD);
        $teamlead->setEnabled(true);
        $foreignUser = self::getUser(11, User::ROLE_USER);
        $foreignUser->setEnabled(true);

        // give the foreign user a team that the teamlead is NOT part of,
        // so the special "subject has no teams" fallback does not kick in
        $team = new Team('foreign team');
        $foreignUser->addTeam($team);

        $permissions = [
            'ROLE_TEAMLEAD' => ['view_other_profile', 'edit_other_profile'],
        ];
        $rpm = $this->getRolePermissionManager($permissions, true);
        $voter = new UserVoter($rpm);

        $token = new UsernamePasswordToken($teamlead, 'bar', $teamlead->getRoles());

        // the role permission "view_other_profile" exists, but the team relation is missing
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $foreignUser, ['view']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $foreignUser, ['edit']));
    }

    /**
     * Same setup as above, but the current user IS teamlead of one of the subject's
     * teams — access should then be granted.
     */
    public function testOtherProfileGrantedWhenUserIsTeamleadOfSubject(): void
    {
        $teamlead = self::getUser(20, User::ROLE_TEAMLEAD);
        $teamlead->setEnabled(true);
        $member = self::getUser(21, User::ROLE_USER);
        $member->setEnabled(true);

        $team = new Team('shared team');
        $team->addUser($member);
        $team->addTeamlead($teamlead);

        $permissions = [
            'ROLE_TEAMLEAD' => ['view_other_profile', 'edit_other_profile'],
        ];
        $rpm = $this->getRolePermissionManager($permissions, true);
        $voter = new UserVoter($rpm);

        $token = new UsernamePasswordToken($teamlead, 'bar', $teamlead->getRoles());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $member, ['view']));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $member, ['edit']));
    }

    /**
     * Verify that disabled profiles can still be edited (e.g. to reactivate them or check historic data).
     */
    public function testOtherProfileAllowedForDisabledSubject(): void
    {
        $teamlead = self::getUser(30, User::ROLE_TEAMLEAD);
        $teamlead->setEnabled(true);
        $member = self::getUser(31, User::ROLE_USER);
        $member->setEnabled(false);

        $team = new Team('shared team');
        $team->addUser($member);
        $team->addTeamlead($teamlead);

        $permissions = [
            'ROLE_TEAMLEAD' => ['view_other_profile', 'edit_other_profile'],
        ];
        $rpm = $this->getRolePermissionManager($permissions, true);
        $voter = new UserVoter($rpm);

        $token = new UsernamePasswordToken($teamlead, 'bar', $teamlead->getRoles());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $member, ['view']));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $member, ['edit']));
    }

    /**
     * Special case in checkUserAccess(): if the subject has no teams at all and the
     * current user is a teamlead/admin, access is granted (small-installation case).
     */
    public function testOtherProfileGrantedForTeamlessSubjectWhenUserIsTeamlead(): void
    {
        $teamlead = self::getUser(40, User::ROLE_TEAMLEAD);
        $teamlead->setEnabled(true);
        $lonelyUser = self::getUser(41, User::ROLE_USER);
        $lonelyUser->setEnabled(true);

        $permissions = [
            'ROLE_TEAMLEAD' => ['view_other_profile', 'edit_other_profile'],
        ];
        $rpm = $this->getRolePermissionManager($permissions, true);
        $voter = new UserVoter($rpm);

        $token = new UsernamePasswordToken($teamlead, 'bar', $teamlead->getRoles());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $lonelyUser, ['view']));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $lonelyUser, ['edit']));
    }

    /**
     * A user with the "<attribute>_other_profile" permission must not be able to manage the roles, password,
     * API token or profile of a subject who holds a role the user cannot assign themselves.
     * Otherwise a lower-privileged user could strip a higher role from the subject or take over its account
     * (directly via password / API token, or indirectly by changing the email and using "password forgotten").
     *
     * @param string|null $actorRole the role of the acting user
     * @param string|null $subjectRole the role held by the edited subject
     * @param int $result expected voter result for the guarded attributes
     */
    #[DataProvider('getProfileManagementTestData')]
    public function testProfileManagementRespectsRoleHierarchy(?string $actorRole, ?string $subjectRole, int $result): void
    {
        $actor = self::getUser(60, $actorRole);
        $actor->setEnabled(true);
        // grant "see all data" so RolePermissionManager::checkUserAccess() passes and the
        // hierarchy guard is the only thing that can still deny access
        $actor->initCanSeeAllData(true);

        $subject = self::getUser(61, $subjectRole);
        $subject->setEnabled(true);

        $permissions = [];
        foreach ([User::ROLE_USER, User::ROLE_TEAMLEAD, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN] as $role) {
            $permissions[$role] = [
                'roles_other_profile',
                'password_other_profile',
                'api-token_other_profile',
                'edit_other_profile',
                'view_other_profile',
                'preferences_other_profile',
            ];
        }
        $voter = new UserVoter($this->getRolePermissionManager($permissions, true));

        $token = new UsernamePasswordToken($actor, 'bar', $actor->getRoles());

        foreach (self::HIERARCHY_GUARDED_ATTRIBUTES as $attribute) {
            self::assertSame($result, $voter->vote($token, $subject, [$attribute]), 'Attribute: ' . $attribute);
        }

        // attributes without hierarchy guard must stay granted in every case,
        // proving the denial above is specific to the guarded attributes
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $subject, ['view']));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $subject, ['preferences']));
    }

    public static function getProfileManagementTestData(): \Generator
    {
        $granted = VoterInterface::ACCESS_GRANTED;
        $denied = VoterInterface::ACCESS_DENIED;

        // a super admin may manage everyone
        yield [User::ROLE_SUPER_ADMIN, User::ROLE_SUPER_ADMIN, $granted];
        yield [User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN, $granted];
        yield [User::ROLE_SUPER_ADMIN, User::ROLE_TEAMLEAD, $granted];
        yield [User::ROLE_SUPER_ADMIN, User::ROLE_USER, $granted];

        // an admin may manage admins and below, but not super admins
        yield [User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN, $denied];
        yield [User::ROLE_ADMIN, User::ROLE_ADMIN, $granted];
        yield [User::ROLE_ADMIN, User::ROLE_TEAMLEAD, $granted];
        yield [User::ROLE_ADMIN, User::ROLE_USER, $granted];

        // a teamlead may manage teamleads and below, but not admins or super admins
        yield [User::ROLE_TEAMLEAD, User::ROLE_SUPER_ADMIN, $denied];
        yield [User::ROLE_TEAMLEAD, User::ROLE_ADMIN, $denied];
        yield [User::ROLE_TEAMLEAD, User::ROLE_TEAMLEAD, $granted];
        yield [User::ROLE_TEAMLEAD, User::ROLE_USER, $granted];

        // a user may only manage other users
        yield [User::ROLE_USER, User::ROLE_SUPER_ADMIN, $denied];
        yield [User::ROLE_USER, User::ROLE_ADMIN, $denied];
        yield [User::ROLE_USER, User::ROLE_TEAMLEAD, $denied];
        yield [User::ROLE_USER, User::ROLE_USER, $granted];
    }

    /**
     * The hierarchy guard must never lock users out of their own profile.
     */
    #[DataProvider('getOwnProfileRoleTestData')]
    public function testOwnProfileIsNotAffectedByRoleHierarchy(string $role): void
    {
        $user = self::getUser(90, $role);
        $user->setEnabled(true);

        $permissions = [
            $role => ['roles_own_profile', 'password_own_profile', 'api-token_own_profile', 'edit_own_profile'],
        ];
        $voter = new UserVoter($this->getRolePermissionManager($permissions, true));

        $token = new UsernamePasswordToken($user, 'bar', $user->getRoles());

        foreach (self::HIERARCHY_GUARDED_ATTRIBUTES as $attribute) {
            self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $user, [$attribute]), 'Attribute: ' . $attribute);
        }
    }

    public static function getOwnProfileRoleTestData(): \Generator
    {
        yield [User::ROLE_USER];
        yield [User::ROLE_TEAMLEAD];
        yield [User::ROLE_ADMIN];
        yield [User::ROLE_SUPER_ADMIN];
    }

    /**
     * A subject holding multiple roles is protected by its highest role.
     */
    public function testProfileManagementDeniedForSubjectWithAdditionalSuperAdminRole(): void
    {
        $actor = self::getUser(80, User::ROLE_ADMIN);
        $actor->setEnabled(true);
        $actor->initCanSeeAllData(true);

        $subject = self::getUser(81, User::ROLE_ADMIN);
        $subject->addRole(User::ROLE_SUPER_ADMIN);
        $subject->setEnabled(true);

        $permissions = [
            User::ROLE_ADMIN => ['roles_other_profile', 'password_other_profile', 'api-token_other_profile', 'edit_other_profile'],
        ];
        $voter = new UserVoter($this->getRolePermissionManager($permissions, true));

        $token = new UsernamePasswordToken($actor, 'bar', $actor->getRoles());

        foreach (self::HIERARCHY_GUARDED_ATTRIBUTES as $attribute) {
            self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $subject, [$attribute]), 'Attribute: ' . $attribute);
        }
    }

    /**
     * Without the role permission "<attribute>_other_profile" the voter must deny,
     * regardless of any team relation between user and subject.
     */
    public function testOtherProfileDeniedWithoutRolePermissionEvenWithTeamRelation(): void
    {
        $teamlead = self::getUser(50, User::ROLE_TEAMLEAD);
        $teamlead->setEnabled(true);
        $member = self::getUser(51, User::ROLE_USER);
        $member->setEnabled(true);

        $team = new Team('shared team');
        $team->addUser($member);
        $team->addTeamlead($teamlead);

        // no "view_other_profile" permission for ROLE_TEAMLEAD
        $permissions = [
            'ROLE_TEAMLEAD' => ['view_own_profile'],
        ];
        $rpm = $this->getRolePermissionManager($permissions, true);
        $voter = new UserVoter($rpm);

        $token = new UsernamePasswordToken($teamlead, 'bar', $teamlead->getRoles());

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $member, ['view']));
    }

    /**
     * The "delete_user" permission is mandatory: neither the role, nor "see all data",
     * nor being teamlead of the subject is sufficient to delete a user.
     */
    #[DataProvider('getOwnProfileRoleTestData')]
    public function testDeleteDeniedWithoutRolePermission(string $role): void
    {
        $actor = self::getUser(100, $role);
        $actor->initCanSeeAllData(true);
        $subject = self::getUser(101, User::ROLE_USER);

        $team = new Team('shared team');
        $team->addUser($subject);
        $team->addTeamlead($actor);

        $permissions = [$role => ['view_user', 'create_user', 'view_other_profile', 'edit_other_profile']];

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voteOnDelete($actor, $subject, $permissions));
    }

    /**
     * Nobody can delete the own account, not even with the "delete_user" permission.
     */
    #[DataProvider('getOwnProfileRoleTestData')]
    public function testDeleteDeniedForOwnAccount(string $role): void
    {
        $user = self::getUser(110, $role);
        $user->initCanSeeAllData(true);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voteOnDelete($user, $user, [$role => ['delete_user']]));
    }

    /**
     * Having the "delete_user" permission is not enough, the user must also have access to the subject.
     * Otherwise, a teamlead with that permission could delete any account, including super admins.
     *
     * @param string $actorRole the role of the acting user, which always owns the "delete_user" permission
     * @param string $subjectRole the role held by the user to delete
     * @param string|null $relation null = subject has no team, "foreign" = subject is in a team without the actor, "member" = both are simple members of the same team, "teamlead" = actor is teamlead of the subject
     */
    #[DataProvider('getDeleteTestData')]
    public function testDeleteWithRolePermissionRequiresUserAccess(string $actorRole, string $subjectRole, ?string $relation, int $result): void
    {
        $actor = self::getUser(120, $actorRole);
        $subject = self::getUser(121, $subjectRole);

        if ($relation !== null) {
            $team = new Team('subject team');
            $team->addUser($subject);
            if ($relation === 'member') {
                $team->addUser($actor);
            } elseif ($relation === 'teamlead') {
                $team->addTeamlead($actor);
            }
        }

        self::assertSame($result, $this->voteOnDelete($actor, $subject, [$actorRole => ['delete_user']]));
    }

    public static function getDeleteTestData(): \Generator
    {
        $granted = VoterInterface::ACCESS_GRANTED;
        $denied = VoterInterface::ACCESS_DENIED;

        // a super admin can delete everyone, no matter which team the subject belongs to
        foreach ([User::ROLE_USER, User::ROLE_TEAMLEAD, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN] as $subjectRole) {
            yield 'super admin deletes teamless ' . $subjectRole => [User::ROLE_SUPER_ADMIN, $subjectRole, null, $granted];
            yield 'super admin deletes foreign ' . $subjectRole => [User::ROLE_SUPER_ADMIN, $subjectRole, 'foreign', $granted];
        }

        foreach ([User::ROLE_TEAMLEAD, User::ROLE_ADMIN] as $actorRole) {
            // regular users are accessible if they have no team or if the actor is their teamlead
            yield $actorRole . ' deletes teamless user' => [$actorRole, User::ROLE_USER, null, $granted];
            yield $actorRole . ' deletes user of own team' => [$actorRole, User::ROLE_USER, 'teamlead', $granted];
            yield $actorRole . ' deletes foreign user' => [$actorRole, User::ROLE_USER, 'foreign', $denied];
            yield $actorRole . ' deletes team colleague' => [$actorRole, User::ROLE_USER, 'member', $denied];

            // the special rule for users without team does not apply to privileged accounts
            // (only for user accounts: timesheets ignore the role of their owner by design,
            // see RolePermissionManager::checkTeamAccessTimesheet())
            foreach ([User::ROLE_TEAMLEAD, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN] as $subjectRole) {
                yield $actorRole . ' deletes teamless ' . $subjectRole => [$actorRole, $subjectRole, null, $denied];
                yield $actorRole . ' deletes foreign ' . $subjectRole => [$actorRole, $subjectRole, 'foreign', $denied];
                yield $actorRole . ' deletes team colleague ' . $subjectRole => [$actorRole, $subjectRole, 'member', $denied];
            }
        }

        // giving the permission to regular users is pointless, but it must not be harmful
        foreach ([User::ROLE_USER, User::ROLE_TEAMLEAD, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN] as $subjectRole) {
            yield 'user deletes teamless ' . $subjectRole => [User::ROLE_USER, $subjectRole, null, $denied];
            yield 'user deletes foreign ' . $subjectRole => [User::ROLE_USER, $subjectRole, 'foreign', $denied];
            yield 'user deletes team colleague ' . $subjectRole => [User::ROLE_USER, $subjectRole, 'member', $denied];
        }
    }

    /**
     * Even with the "delete_user" permission and access to the subject, nobody can delete a user
     * who holds a role that the actor cannot assign.
     */
    #[DataProvider('getProfileManagementTestData')]
    public function testDeleteRespectsRoleHierarchy(string $actorRole, string $subjectRole, int $result): void
    {
        $permissions = [$actorRole => ['delete_user']];

        // access is given, because the actor is teamlead of the subject
        $actor = self::getUser(160, $actorRole);
        $subject = self::getUser(161, $subjectRole);
        $team = new Team('shared team');
        $team->addUser($subject);
        $team->addTeamlead($actor);
        self::assertSame($result, $this->voteOnDelete($actor, $subject, $permissions), 'Actor is teamlead of subject');

        // access is given, because the actor can see all data
        $actor = self::getUser(162, $actorRole);
        $actor->initCanSeeAllData(true);
        $subject = self::getUser(163, $subjectRole);
        self::assertSame($result, $this->voteOnDelete($actor, $subject, $permissions), 'Actor can see all data');
    }

    /**
     * A subject holding multiple roles is protected by its highest role.
     */
    public function testDeleteDeniedForSubjectWithAdditionalSuperAdminRole(): void
    {
        $actor = self::getUser(170, User::ROLE_ADMIN);
        $actor->initCanSeeAllData(true);
        $subject = self::getUser(171, User::ROLE_ADMIN);
        $subject->addRole(User::ROLE_SUPER_ADMIN);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voteOnDelete($actor, $subject, [User::ROLE_ADMIN => ['delete_user']]));
    }

    /**
     * Admins usually own the "view_all_data" permission, which gives access to users of every team.
     */
    public function testDeleteGrantedForForeignUserWhenActorCanSeeAllData(): void
    {
        $actor = self::getUser(130, User::ROLE_ADMIN);
        $actor->initCanSeeAllData(true);
        $subject = self::getUser(131, User::ROLE_USER);

        $team = new Team('foreign team');
        $team->addUser($subject);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voteOnDelete($actor, $subject, [User::ROLE_ADMIN => ['delete_user']]));
    }

    /**
     * Deactivated accounts can be deleted as well.
     */
    public function testDeleteGrantedForDisabledSubject(): void
    {
        $actor = self::getUser(140, User::ROLE_TEAMLEAD);
        $subject = self::getUser(141, User::ROLE_USER);
        $subject->setEnabled(false);

        $team = new Team('shared team');
        $team->addUser($subject);
        $team->addTeamlead($actor);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voteOnDelete($actor, $subject, [User::ROLE_TEAMLEAD => ['delete_user']]));
    }

    /**
     * System accounts are protected, even if the actor is teamlead of the account.
     */
    public function testDeleteDeniedForSystemAccount(): void
    {
        $actor = self::getUser(150, User::ROLE_TEAMLEAD);
        $subject = self::getUser(151, User::ROLE_USER);
        $subject->setSystemAccount(true);

        $team = new Team('shared team');
        $team->addUser($subject);
        $team->addTeamlead($actor);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voteOnDelete($actor, $subject, [User::ROLE_TEAMLEAD => ['delete_user']]));
    }

    /**
     * @param array<string, array<string>> $permissions
     */
    private function voteOnDelete(User $actor, User $subject, array $permissions): int
    {
        $voter = new UserVoter($this->getRolePermissionManager($permissions, true));
        $token = new UsernamePasswordToken($actor, 'bar', $actor->getRoles());

        return $voter->vote($token, $subject, ['delete']);
    }
}
