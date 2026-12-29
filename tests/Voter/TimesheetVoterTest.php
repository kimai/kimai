<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Voter;

use App\Configuration\ConfigLoaderInterface;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Form\Model\MultiUserTimesheet;
use App\Tests\Mocks\SystemConfigurationFactory;
use App\Timesheet\LockdownService;
use App\Voter\TimesheetVoter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

#[CoversClass(TimesheetVoter::class)]
class TimesheetVoterTest extends AbstractVoterTestCase
{
    protected function getVoter(string $voterClass): TimesheetVoter
    {
        return $this->getLockdownVoter();
    }

    private function assertVote(User $user, Timesheet $subject, string $attribute, int $result): void
    {
        $token = new UsernamePasswordToken($user, 'bar', $user->getRoles());
        $sut = $this->getVoter(TimesheetVoter::class);

        self::assertSame($result, $sut->vote($token, $subject, [$attribute]));
    }

    #[DataProvider('getTestData')]
    public function testVote(User $user, Timesheet $subject, string $attribute, int $result): void
    {
        $this->assertVote($user, $subject, $attribute, $result);
    }

    public static function getTestData(): \Iterator
    {
        $user0 = self::getTestUser(0, 'unknown');
        $user1 = self::getTestUser(1, User::ROLE_USER);
        $user2 = self::getTestUser(2, User::ROLE_TEAMLEAD);
        $user3 = self::getTestUser(3, User::ROLE_ADMIN);
        $user4 = self::getTestUser(4, User::ROLE_SUPER_ADMIN);

        $timesheet1 = self::getTimesheet($user1);
        $timesheet2 = self::getTimesheet($user2);
        $timesheet3 = self::getTimesheet($user3);
        $timesheet4 = self::getTimesheet($user4);
        $timesheet5 = self::getTimesheet($user2);
        $timesheet5->setExported(true);
        $timesheet6 = self::getTimesheet($user1);
        $timesheet6->getActivity()?->setVisible(false);

        $result = VoterInterface::ACCESS_GRANTED;
        $times = [
            [$user1, $timesheet1],
            [$user2, $timesheet2],
            [$user3, $timesheet3],
            [$user4, $timesheet4],
            [$user2, $timesheet1],
            [$user3, $timesheet2],
            [$user4, $timesheet3],
        ];
        foreach ($times as $timeEntry) {
            yield [$timeEntry[0], $timeEntry[1], 'start', $result];
            yield [$timeEntry[0], $timeEntry[1], 'stop', $result];
            yield [$timeEntry[0], $timeEntry[1], 'edit', $result];
            yield [$timeEntry[0], $timeEntry[1], 'delete', $result];
            yield [$timeEntry[0], $timeEntry[1], 'export', $result];
        }

        $result = VoterInterface::ACCESS_DENIED;
        $times = [
            [$user1, $timesheet4],
        ];
        foreach ($times as $timeEntry) {
            yield [$timeEntry[0], $timeEntry[1], 'start', $result];
            yield [$timeEntry[0], $timeEntry[1], 'stop', $result];
            yield [$timeEntry[0], $timeEntry[1], 'edit', $result];
            yield [$timeEntry[0], $timeEntry[1], 'delete', $result];
            yield [$timeEntry[0], $timeEntry[1], 'export', $result];
        }
    }

    #[DataProvider('getLockDownTestData')]
    public function testWithLockdown(string $permission, int $expected, string $beginModifier, string $lockdownBegin, string $lockdownEnd, ?string $lockdownGrace): void
    {
        $user = self::getTestUser(1, User::ROLE_USER);

        $begin = new \DateTime('now');
        $begin->modify($beginModifier);

        $timesheet = new Timesheet();
        $timesheet->setBegin($begin);
        $timesheet->setUser($user);

        $token = new UsernamePasswordToken($user, 'bar', $user->getRoles());
        $sut = $this->getLockdownVoter($lockdownBegin, $lockdownEnd, $lockdownGrace);

        self::assertSame($expected, $sut->vote($token, $timesheet, [$permission]));
    }

    public static function getLockDownTestData(): \Iterator
    {
        yield ['view', VoterInterface::ACCESS_GRANTED, '+1 days', 'first day of this month', 'last day of this month', '+10 days'];
        yield ['start', VoterInterface::ACCESS_DENIED, '+1 days', 'first day of this month', 'last day of this month', '+10 days'];
        yield ['duplicate', VoterInterface::ACCESS_DENIED, '+1 days', 'first day of this month', 'last day of this month', '+10 days'];
        yield ['delete', VoterInterface::ACCESS_GRANTED, '+1 days', 'first day of this month', 'last day of this month', '+10 days'];
        yield ['edit', VoterInterface::ACCESS_DENIED, '-50 days', 'first day of last month', 'last day of last month', '+1 days'];
        yield ['duplicate', VoterInterface::ACCESS_DENIED, '-50 days', 'first day of last month', 'last day of last month', '+1 days'];
        yield ['delete', VoterInterface::ACCESS_DENIED, '-50 days', 'first day of last month', 'last day of last month', '+1 days'];
    }

    public function testSpecialCases(): void
    {
        $user1 = self::getTestUser(1, User::ROLE_USER);
        $user2 = self::getTestUser(2, User::ROLE_TEAMLEAD);
        $user3 = self::getTestUser(3, User::ROLE_ADMIN);
        $user4 = self::getTestUser(4, User::ROLE_SUPER_ADMIN);

        // unknown attribute
        $timesheet = self::getTimesheet($user3);
        $this->assertVote($user3, $timesheet, 'edit2', VoterInterface::ACCESS_ABSTAIN);

        $timesheet = self::getTimesheet($user2);
        $timesheet->setExported(true);
        // edit exported timesheet disallowed for teamleads
        $this->assertVote($user2, $timesheet, 'edit', VoterInterface::ACCESS_DENIED);
        $this->assertVote($user2, $timesheet, 'delete', VoterInterface::ACCESS_DENIED);
        // but allowed for admins
        $this->assertVote($user4, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($user4, $timesheet, 'delete', VoterInterface::ACCESS_GRANTED);

        // hidden activities might not be started
        $timesheet = self::getTimesheet($user1);
        $timesheet->getActivity()?->setVisible(false);
        $this->assertVote($user2, $timesheet, 'start', VoterInterface::ACCESS_DENIED);

        // hidden projects might not be started
        $timesheet = self::getTimesheet($user1);
        $timesheet->getProject()?->setVisible(false);
        $this->assertVote($user2, $timesheet, 'start', VoterInterface::ACCESS_DENIED);

        // hidden customers might not be started
        $timesheet = self::getTimesheet($user1);
        $timesheet->getProject()?->getCustomer()?->setVisible(false);
        $this->assertVote($user2, $timesheet, 'start', VoterInterface::ACCESS_DENIED);
        // cannot start timesheet without activity
        $timesheet = new Timesheet();
        $project = new Project();
        $project->setCustomer(new Customer('foo'));
        $timesheet->setUser($user2)->setProject($project);
        $this->assertVote($user2, $timesheet, 'start', VoterInterface::ACCESS_DENIED);
        // cannot start timesheet without project
        $timesheet = new Timesheet();
        $timesheet->setUser($user2)->setActivity(new Activity());
        $this->assertVote($user2, $timesheet, 'start', VoterInterface::ACCESS_DENIED);
    }

    /**
     * @return \Generator<array{0: string, 1: int}>
     */
    public static function getProjectLockedAttributes(): \Generator
    {
        // everything that changes a stopped timesheet is forbidden inside a locked project period
        yield ['create', VoterInterface::ACCESS_DENIED];
        yield ['edit', VoterInterface::ACCESS_DENIED];
        yield ['delete', VoterInterface::ACCESS_DENIED];
        yield ['duplicate', VoterInterface::ACCESS_DENIED];
        // reading a locked record stays possible, the project remains visible for reporting and invoicing
        yield ['view', VoterInterface::ACCESS_GRANTED];
        yield ['export', VoterInterface::ACCESS_GRANTED];
        yield ['view_rate', VoterInterface::ACCESS_GRANTED];
        yield ['is_owner', VoterInterface::ACCESS_GRANTED];
    }

    #[DataProvider('getProjectLockedAttributes')]
    public function testProjectLockedUntil(string $attribute, int $expected): void
    {
        $user = self::getUser(1, User::ROLE_SUPER_ADMIN);

        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('2020-06-15 10:00:00'));
        $timesheet->setEnd(new \DateTime('2020-06-15 12:00:00'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('2020-06-30 23:59:59'));

        $this->assertVote($user, $timesheet, $attribute, $expected);
    }

    /**
     * @return \Generator<array{0: string, 1: int}>
     */
    public static function getProjectLockedAttributesForRunningRecord(): \Generator
    {
        yield ['create', VoterInterface::ACCESS_DENIED];
        yield ['start', VoterInterface::ACCESS_DENIED];
        yield ['stop', VoterInterface::ACCESS_DENIED];
        yield ['delete', VoterInterface::ACCESS_DENIED];
        yield ['duplicate', VoterInterface::ACCESS_DENIED];
        // a running record must stay editable, otherwise it could neither be stopped nor
        // moved out of the locked period - the validator rejects saving it with a locked begin date
        yield ['edit', VoterInterface::ACCESS_GRANTED];
        yield ['view', VoterInterface::ACCESS_GRANTED];
    }

    #[DataProvider('getProjectLockedAttributesForRunningRecord')]
    public function testProjectLockedUntilForRunningRecord(string $attribute, int $expected): void
    {
        $user = self::getUser(1, User::ROLE_SUPER_ADMIN);

        // started inside the locked period and never stopped
        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('2020-06-15 10:00:00'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('2020-06-30 23:59:59'));

        $this->assertVote($user, $timesheet, $attribute, $expected);
    }

    /**
     * @return \Generator<array{0: string}>
     */
    public static function getProjectUnlockedAttributes(): \Generator
    {
        yield ['create'];
        yield ['start'];
        yield ['stop'];
        yield ['edit'];
        yield ['delete'];
        yield ['duplicate'];
        yield ['view'];
    }

    #[DataProvider('getProjectUnlockedAttributes')]
    public function testTimesheetAfterLockedPeriodIsNotAffected(string $attribute): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('2020-07-01 00:00:00'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('2020-06-30 23:59:59'));

        $this->assertVote($user, $timesheet, $attribute, VoterInterface::ACCESS_GRANTED);
    }

    public function testProjectLockDateIsIncluded(): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        $timesheet = self::getTimesheet($user);
        // the very last second of the lock date is still locked
        $timesheet->setBegin(new \DateTime('2020-06-30 23:59:59'));
        $timesheet->setEnd(new \DateTime('2020-07-02 10:00:00'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('2020-06-30 23:59:59'));

        $this->assertVote($user, $timesheet, 'edit', VoterInterface::ACCESS_DENIED);

        // the first second of the next day is not
        $timesheet->setBegin(new \DateTime('2020-07-01 00:00:00'));
        $this->assertVote($user, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
    }

    public function testProjectLockAppliesToEveryRole(): void
    {
        // the lock has no exceptions, not even for admins
        foreach ([User::ROLE_USER, User::ROLE_TEAMLEAD, User::ROLE_ADMIN, User::ROLE_SUPER_ADMIN] as $role) {
            $user = self::getUser(1, $role);

            $timesheet = self::getTimesheet($user);
            $timesheet->setBegin(new \DateTime('2020-06-15 10:00:00'));
            $timesheet->setEnd(new \DateTime('2020-06-15 12:00:00'));
            $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('2020-06-30 23:59:59'));

            $this->assertVote($user, $timesheet, 'edit', VoterInterface::ACCESS_DENIED);
            $this->assertVote($user, $timesheet, 'delete', VoterInterface::ACCESS_DENIED);
            $this->assertVote($user, $timesheet, 'duplicate', VoterInterface::ACCESS_DENIED);
        }
    }

    public function testRunningTimesheetInLockedPeriodCannotBeStopped(): void
    {
        $user = self::getUser(1, User::ROLE_SUPER_ADMIN);

        // started before the lock date and still running
        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('-2 months'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('-1 month'));

        $this->assertVote($user, $timesheet, 'stop', VoterInterface::ACCESS_DENIED);
    }

    public function testRunningTimesheetAfterLockedPeriodCanBeStopped(): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('-2 days'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('-1 month'));

        $this->assertVote($user, $timesheet, 'stop', VoterInterface::ACCESS_GRANTED);
    }

    public function testRestartingAnOldRecordUsesTheDateOfTheNewRecord(): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        // a stopped record is only the template for a new record, which will begin "now".
        // the lock is in the past, so a new record can be created from it.
        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('-2 months'));
        $timesheet->setEnd(new \DateTime('-2 months +1 hour'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('-1 month'));

        $this->assertVote($user, $timesheet, 'start', VoterInterface::ACCESS_GRANTED);
        // copying keeps the original dates and is therefore forbidden
        $this->assertVote($user, $timesheet, 'duplicate', VoterInterface::ACCESS_DENIED);
    }

    public function testRestartingIsDeniedWhenLockDateIsInTheFuture(): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        // the whole project is frozen up to a future date, so nothing can be booked at all
        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('-2 months'));
        $timesheet->setEnd(new \DateTime('-2 months +1 hour'));
        $timesheet->getProject()?->setLockedUntil(new \DateTimeImmutable('+1 month'));

        $this->assertVote($user, $timesheet, 'start', VoterInterface::ACCESS_DENIED);
    }

    public function testProjectWithoutLockDateIsNotAffected(): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        $timesheet = self::getTimesheet($user);
        $timesheet->setBegin(new \DateTime('2010-01-01 10:00:00'));

        $this->assertVote($user, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($user, $timesheet, 'delete', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($user, $timesheet, 'stop', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($user, $timesheet, 'duplicate', VoterInterface::ACCESS_GRANTED);
    }

    public function testTimesheetWithoutProjectIsNotAffected(): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        $timesheet = new Timesheet();
        $timesheet->setUser($user);
        $timesheet->setBegin(new \DateTime('2020-06-15 10:00:00'));

        $this->assertVote($user, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($user, $timesheet, 'stop', VoterInterface::ACCESS_GRANTED);
    }

    public function testIsOwnerGrantedForOwnTimesheet(): void
    {
        // is_owner bypasses the RolePermissionManager entirely: a user with no
        // role/permissions at all must still be recognised as the owner.
        $owner = self::getUser(1, 'unknown');

        $timesheet = self::getTimesheet($owner);

        $this->assertVote($owner, $timesheet, 'is_owner', VoterInterface::ACCESS_GRANTED);
    }

    public function testIsOwnerDeniedForOtherUsersTimesheet(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $other = self::getUser(2, User::ROLE_SUPER_ADMIN);

        $timesheet = self::getTimesheet($owner);

        // even a super admin is not the *owner* of someone else's timesheet
        $this->assertVote($other, $timesheet, 'is_owner', VoterInterface::ACCESS_DENIED);
    }

    public function testIsOwnerDeniedWhenTimesheetHasNoUser(): void
    {
        $user = self::getUser(1, User::ROLE_USER);

        $timesheet = new Timesheet();

        $this->assertVote($user, $timesheet, 'is_owner', VoterInterface::ACCESS_DENIED);
    }

    public function testIsOwnerDeniedForMultiUserTimesheetEvenWhenSameUser(): void
    {
        // A MultiUserTimesheet is explicitly excluded from being "owned",
        // regardless of the assigned user.
        $owner = self::getUser(1, User::ROLE_USER);

        $timesheet = new MultiUserTimesheet();
        $timesheet->setUser($owner);

        $this->assertVote($owner, $timesheet, 'is_owner', VoterInterface::ACCESS_DENIED);
    }

    private static function getTimesheet($user): Timesheet
    {
        $activity = new Activity();
        $project = new Project();
        $customer = new Customer('foo');
        $activity->setProject($project);
        $project->setCustomer($customer);

        $timesheet = new Timesheet();
        $timesheet->setUser($user);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        return $timesheet;
    }

    private static function getTestUser(int $id, string $role): User
    {
        $user = self::createStub(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getRoles')->willReturn([$role]);
        $user->method('getTeams')->willReturn([]);
        $user->method('getTimezone')->willReturn(date_default_timezone_get());

        return $user;
    }

    private function getLockdownVoter(?string $lockdownBegin = null, ?string $lockdownEnd = null, ?string $lockdownGrace = null): TimesheetVoter
    {
        $loader = $this->createMock(ConfigLoaderInterface::class);
        $config = SystemConfigurationFactory::create($loader, [
            'timesheet' => [
                'rules' => [
                    'lockdown_period_start' => $lockdownBegin,
                    'lockdown_period_end' => $lockdownEnd,
                    'lockdown_grace_period' => $lockdownGrace,
                ],
            ]
        ]);

        return new TimesheetVoter($this->getRolePermissionManager(), new LockdownService($config));
    }

    /**
     * @return array<string>
     */
    public static function teamCheckedAttributes(): array
    {
        // Attributes that go through the new checkTeamAccessTimesheet() gate when
        // accessing another user's timesheet. 'start' is excluded because it
        // additionally requires visibility on project/activity (canStart()).
        return ['view', 'edit', 'delete', 'export', 'view_rate', 'edit_rate', 'edit_export', 'edit_billable', 'stop'];
    }

    public function testOwnerCanAccessOwnTimesheetEvenWithRestrictiveTeams(): void
    {
        // Owner short-circuit: the team gate must NOT apply to the user's own timesheet.
        $owner = self::getUser(1, User::ROLE_USER);

        $customer = new Customer('Acme');
        $customer->addTeam(new Team('locked customer team'));

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam(new Team('locked project team'));

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('locked activity team'));

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($owner, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($owner, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($owner, $timesheet, 'delete', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($owner, $timesheet, 'export', VoterInterface::ACCESS_GRANTED);
    }

    public function testTeamleadDeniedWhenOnlyPlainMemberOfOwnerTeam(): void
    {
        // Headline new behaviour: a TEAMLEAD role with view_other_timesheet must
        // not access another user's timesheet by being a plain team member —
        // they must be the team's teamlead.
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $sharedTeam = new Team('shared');
        $sharedTeam->addUser($owner);
        $sharedTeam->addUser($requester);

        $timesheet = self::getTimesheetFor($owner);

        foreach (self::teamCheckedAttributes() as $attribute) {
            $this->assertVote($requester, $timesheet, $attribute, VoterInterface::ACCESS_DENIED);
        }
    }

    public function testTeamleadGrantedWhenTeamleadOfOwnerTeam(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $sharedTeam = new Team('shared');
        $sharedTeam->addUser($owner);
        $sharedTeam->addTeamlead($requester);

        $timesheet = self::getTimesheetFor($owner);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'delete', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'export', VoterInterface::ACCESS_GRANTED);
    }

    public function testTeamleadDeniedWhenOnlyTeamleadOfUnrelatedTeam(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $ownerTeam = new Team('owner team');
        $ownerTeam->addUser($owner);

        $unrelated = new Team('unrelated');
        $unrelated->addTeamlead($requester);

        $timesheet = self::getTimesheetFor($owner);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_DENIED);
        $this->assertVote($requester, $timesheet, 'edit', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamleadGrantedWhenOwnerHasNoTeams(): void
    {
        // Owner has no teams -> teamlead gate is permissive.
        // This is independent of the owner's role by design: it applies to teamleads, admins, super-admins
        // and system accounts as well, see RolePermissionManager::checkTeamAccessTimesheet().
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $timesheet = self::getTimesheetFor($owner);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
    }

    /**
     * @return \Generator<string, array{0: string, 1: bool}>
     */
    public static function getPrivilegedOwners(): \Generator
    {
        yield 'teamlead' => [User::ROLE_TEAMLEAD, false];
        yield 'admin' => [User::ROLE_ADMIN, false];
        yield 'super admin' => [User::ROLE_SUPER_ADMIN, false];
        yield 'system account' => [User::ROLE_USER, true];
        yield 'super admin system account' => [User::ROLE_SUPER_ADMIN, true];
    }

    /**
     * Intended behavior: timesheets are protected by teams, not by the role of their owner.
     * See RolePermissionManager::checkTeamAccessTimesheet().
     */
    #[DataProvider('getPrivilegedOwners')]
    public function testTeamleadGrantedWhenPrivilegedOwnerHasNoTeams(string $ownerRole, bool $systemAccount): void
    {
        $owner = self::getUser(1, $ownerRole);
        $owner->setSystemAccount($systemAccount);
        $teamlead = self::getUser(2, User::ROLE_TEAMLEAD);
        $regularUser = self::getUser(3, User::ROLE_USER);

        $timesheet = self::getTimesheetFor($owner);

        foreach (['view', 'edit', 'delete', 'export', 'view_rate'] as $attribute) {
            $this->assertVote($teamlead, $timesheet, $attribute, VoterInterface::ACCESS_GRANTED);
            // the "*_other_timesheet" permission is still required
            $this->assertVote($regularUser, $timesheet, $attribute, VoterInterface::ACCESS_DENIED);
        }
    }

    #[DataProvider('getPrivilegedOwners')]
    public function testTeamleadDeniedWhenPrivilegedOwnerIsInForeignTeam(string $ownerRole, bool $systemAccount): void
    {
        // adding the owner to a team is the supported way to protect the records from other teamleads
        $owner = self::getUser(1, $ownerRole);
        $owner->setSystemAccount($systemAccount);
        $teamlead = self::getUser(2, User::ROLE_TEAMLEAD);

        $team = new Team('owner team');
        $team->addUser($owner);

        $timesheet = self::getTimesheetFor($owner);

        foreach (['view', 'edit', 'delete', 'export', 'view_rate'] as $attribute) {
            $this->assertVote($teamlead, $timesheet, $attribute, VoterInterface::ACCESS_DENIED);
        }
    }

    public function testTeamleadDeniedWhenCustomerTeamBlocks(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        // Even though requester is a teamlead of the owner's team, the customer
        // team blocks access.
        $sharedTeam = new Team('shared');
        $sharedTeam->addUser($owner);
        $sharedTeam->addTeamlead($requester);

        $customer = new Customer('Acme');
        $customer->addTeam(new Team('locked customer team'));

        $project = new Project();
        $project->setCustomer($customer);
        $activity = new Activity();
        $activity->setProject($project);

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_DENIED);
        $this->assertVote($requester, $timesheet, 'edit', VoterInterface::ACCESS_DENIED);
        $this->assertVote($requester, $timesheet, 'delete', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamleadDeniedWhenProjectTeamBlocks(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $sharedTeam = new Team('shared');
        $sharedTeam->addUser($owner);
        $sharedTeam->addTeamlead($requester);

        $project = new Project();
        $project->setCustomer(new Customer('Acme'));
        $project->addTeam(new Team('locked project team'));

        $activity = new Activity();
        $activity->setProject($project);

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamleadDeniedWhenActivityTeamBlocks(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $sharedTeam = new Team('shared');
        $sharedTeam->addUser($owner);
        $sharedTeam->addTeamlead($requester);

        $project = new Project();
        $project->setCustomer(new Customer('Acme'));

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('locked activity team'));

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamleadGrantedThroughFullTeamChainAsMemberAndTeamlead(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $customerTeam = new Team('customer team');
        $customer = new Customer('Acme');
        $customer->addTeam($customerTeam);
        $customerTeam->addUser($requester);

        $projectTeam = new Team('project team');
        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($projectTeam);
        $projectTeam->addUser($requester);

        $activityTeam = new Team('activity team');
        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam($activityTeam);
        $activityTeam->addUser($requester);

        $ownerTeam = new Team('owner team');
        $ownerTeam->addUser($owner);
        $ownerTeam->addTeamlead($requester);

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'delete', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'export', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($requester, $timesheet, 'view_rate', VoterInterface::ACCESS_GRANTED);
    }

    public function testSuperAdminCanAccessOtherTimesheetDespiteRestrictiveTeams(): void
    {
        // SUPER_ADMIN gets canSeeAllData via isSuperAdmin() — short-circuits every team gate.
        $owner = self::getUser(1, User::ROLE_USER);
        $admin = self::getUser(99, User::ROLE_SUPER_ADMIN);

        $ownerTeam = new Team('owner team');
        $ownerTeam->addUser($owner);

        $customer = new Customer('Acme');
        $customer->addTeam(new Team('locked customer team'));

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam(new Team('locked project team'));

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('locked activity team'));

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        self::assertTrue($admin->canSeeAllData());
        $this->assertVote($admin, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($admin, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($admin, $timesheet, 'delete', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($admin, $timesheet, 'export', VoterInterface::ACCESS_GRANTED);
    }

    public function testAdminWithoutCanSeeAllDataIsBlockedByCustomerTeam(): void
    {
        // ROLE_ADMIN does NOT automatically have canSeeAllData() — only SUPER_ADMIN does.
        // An ADMIN without the flag is subject to the team gate just like everyone else.
        // Documents that the new check tightens admin access too.
        $owner = self::getUser(1, User::ROLE_USER);
        $admin = self::getUser(3, User::ROLE_ADMIN);
        self::assertFalse($admin->canSeeAllData());

        $customer = new Customer('Acme');
        $customer->addTeam(new Team('locked customer team'));

        $project = new Project();
        $project->setCustomer($customer);
        $activity = new Activity();
        $activity->setProject($project);

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($admin, $timesheet, 'view', VoterInterface::ACCESS_DENIED);
        $this->assertVote($admin, $timesheet, 'edit', VoterInterface::ACCESS_DENIED);
    }

    public function testAdminCanSeeAllDataBypassesAllTeamGates(): void
    {
        // Activating canSeeAllData on a non-super-admin must restore full access.
        $owner = self::getUser(1, User::ROLE_USER);
        $admin = self::getUser(3, User::ROLE_ADMIN);
        $admin->initCanSeeAllData(true);

        $ownerTeam = new Team('owner team');
        $ownerTeam->addUser($owner);

        $customer = new Customer('Acme');
        $customer->addTeam(new Team('locked customer team'));

        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam(new Team('locked project team'));

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('locked activity team'));

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($admin, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($admin, $timesheet, 'edit', VoterInterface::ACCESS_GRANTED);
    }

    public function testRoleUserDeniedOnOtherTimesheetEvenWhenTeamGatePasses(): void
    {
        // ROLE_USER has only *_own_timesheet permissions. The team gate may pass,
        // but the role still has no _other permission → denied. Defence-in-depth check.
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_USER);

        // No teams anywhere — team gate is fully permissive.
        $timesheet = self::getTimesheetFor($owner);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_DENIED);
        $this->assertVote($requester, $timesheet, 'edit', VoterInterface::ACCESS_DENIED);
        $this->assertVote($requester, $timesheet, 'export', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamleadGrantedWhenTeamleadOfOneOfMultipleOwnerTeams(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $teamA = new Team('A');
        $teamB = new Team('B');
        $teamA->addUser($owner);
        $teamB->addUser($owner);

        // Plain member of A, teamlead of B — granted because at least one match.
        $teamA->addUser($requester);
        $teamB->addTeamlead($requester);

        $timesheet = self::getTimesheetFor($owner);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
    }

    public function testTeamleadDeniedWhenMemberOfAllButTeamleadOfNoneOfOwnerTeams(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $teamA = new Team('A');
        $teamB = new Team('B');
        $teamA->addUser($owner);
        $teamB->addUser($owner);
        $teamA->addUser($requester);
        $teamB->addUser($requester);

        $timesheet = self::getTimesheetFor($owner);

        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_DENIED);
    }

    public function testTeamleadGrantedWhenOwnerTeamHasNoTeamsAndChainsAreMemberOnly(): void
    {
        // Confirms that the customer/project/activity gate uses the simpler
        // "is member" rule (not teamlead) — only the final owner-team gate
        // requires teamlead.
        $owner = self::getUser(1, User::ROLE_USER);
        $requester = self::getUser(2, User::ROLE_TEAMLEAD);

        $customerTeam = new Team('customer team');
        $customer = new Customer('Acme');
        $customer->addTeam($customerTeam);
        $customerTeam->addUser($requester); // plain member is enough here

        $project = new Project();
        $project->setCustomer($customer);
        $activity = new Activity();
        $activity->setProject($project);

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        // Owner has no teams -> teamlead gate is permissive.
        $this->assertVote($requester, $timesheet, 'view', VoterInterface::ACCESS_GRANTED);
    }

    /**
     * Reproduces GHSA-c6w6-57jj-62vh.
     *
     * After a user loses team access to a project, "restart" (start) and
     * "duplicate" must NOT be allowed on one of their own historical timesheets:
     * both operations derive a brand-new record from the old entry and would
     * therefore create a new write under the now-unauthorized project/activity.
     *
     * The "_own_timesheet" branch in the voter currently short-circuits before
     * checkTeamAccess*() runs, so this test FAILS on vulnerable code (the voter
     * returns ACCESS_GRANTED) and documents the expected secure behaviour.
     */
    public function testStartAndDuplicateDeniedAfterProjectAccessRevoked(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);

        // The project is now restricted to a team the owner is NOT a member of.
        // This is the post-revocation state from the advisory's PoC.
        $restrictedTeam = new Team('restricted after revocation');

        $customer = new Customer('Acme');
        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($restrictedTeam);

        $activity = new Activity();
        $activity->setProject($project);

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($owner, $timesheet, 'start', VoterInterface::ACCESS_DENIED);
        $this->assertVote($owner, $timesheet, 'duplicate', VoterInterface::ACCESS_DENIED);
    }

    /**
     * Reproduces GHSA-c6w6-57jj-62vh for activity-level restriction.
     *
     * Even if the project is unrestricted, a restricted activity (a team the
     * owner is no longer in) must block restart/duplicate.
     */
    public function testStartAndDuplicateDeniedAfterActivityAccessRevoked(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);

        $customer = new Customer('Acme');
        $project = new Project();
        $project->setCustomer($customer);

        $activity = new Activity();
        $activity->setProject($project);
        $activity->addTeam(new Team('restricted after revocation'));

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($owner, $timesheet, 'start', VoterInterface::ACCESS_DENIED);
        $this->assertVote($owner, $timesheet, 'duplicate', VoterInterface::ACCESS_DENIED);
    }

    /**
     * Positive control for GHSA-c6w6-57jj-62vh: when the owner still has team
     * access to the project and activity, restart/duplicate stay allowed.
     * Guards the fix against over-restriction.
     */
    public function testStartAndDuplicateGrantedWhenOwnerStillHasProjectAccess(): void
    {
        $owner = self::getUser(1, User::ROLE_USER);

        $team = new Team('still a member');
        $team->addUser($owner);

        $customer = new Customer('Acme');
        $project = new Project();
        $project->setCustomer($customer);
        $project->addTeam($team);

        $activity = new Activity();
        $activity->setProject($project);

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        $this->assertVote($owner, $timesheet, 'start', VoterInterface::ACCESS_GRANTED);
        $this->assertVote($owner, $timesheet, 'duplicate', VoterInterface::ACCESS_GRANTED);
    }

    private static function getTimesheetFor(User $owner, ?Team $customerTeam = null, ?Team $projectTeam = null, ?Team $activityTeam = null): Timesheet
    {
        $customer = new Customer('Acme');
        if ($customerTeam !== null) {
            $customer->addTeam($customerTeam);
        }
        $project = new Project();
        $project->setCustomer($customer);
        if ($projectTeam !== null) {
            $project->addTeam($projectTeam);
        }
        $activity = new Activity();
        $activity->setProject($project);
        if ($activityTeam !== null) {
            $activity->addTeam($activityTeam);
        }

        $timesheet = new Timesheet();
        $timesheet->setUser($owner);
        $timesheet->setProject($project);
        $timesheet->setActivity($activity);

        return $timesheet;
    }
}
