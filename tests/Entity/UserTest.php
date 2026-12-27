<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Entity;

use App\Constants;
use App\Entity\Team;
use App\Entity\TeamMember;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Export\Spreadsheet\ColumnDefinition;
use App\Export\Spreadsheet\Extractor\AnnotationExtractor;
use App\Tests\Security\TestUserEntity;
use App\WorkingTime\Mode\WorkingTimeModeDay;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[CoversClass(User::class)]
class UserTest extends TestCase
{
    public function testDefaultValues(): void
    {
        $user = new User();
        self::assertInstanceOf(EquatableInterface::class, $user);
        self::assertInstanceOf(UserInterface::class, $user);
        self::assertInstanceOf(ArrayCollection::class, $user->getPreferences());
        self::assertEquals([], $user->getVisiblePreferences());
        self::assertNull($user->getTitle());
        self::assertNull($user->getAvatar());
        self::assertNull($user->getAlias());
        self::assertNull($user->getId());
        self::assertNull($user->getAccountNumber());
        self::assertNull($user->getApiToken());
        self::assertNull($user->getPlainApiToken());
        self::assertFalse($user->hasTotpSecret());
        self::assertNull($user->getTotpSecret());
        self::assertEquals(User::DEFAULT_LANGUAGE, $user->getLanguage());
        self::assertEquals(User::DEFAULT_LANGUAGE, $user->getLocale());
        self::assertFalse($user->hasTeamAssignment());
        self::assertFalse($user->canSeeAllData());
        self::assertFalse($user->isExportDecimal());
        self::assertFalse($user->isSystemAccount());
        self::assertFalse($user->isPasswordRequestNonExpired(-1));
        self::assertFalse($user->isPasswordRequestNonExpired(0));
        self::assertFalse($user->isPasswordRequestNonExpired(3599));
        self::assertFalse($user->isPasswordRequestNonExpired(PHP_INT_MAX));

        $user->setUserIdentifier('foo');
        self::assertEquals('foo', $user->getUserIdentifier());
        self::assertEquals('foo', $user->getIdentifier());
        self::assertEquals('foo', $user->getDisplayName());
        $user->setAlias('BAR');
        self::assertEquals('BAR', $user->getDisplayName());

        $user->setAvatar('https://www.gravatar.com/avatar/00000000000000000000000000000000?d=retro&f=y');
        self::assertEquals('https://www.gravatar.com/avatar/00000000000000000000000000000000?d=retro&f=y', $user->getAvatar());

        $user->setApiToken('nbvfdswe34567ujko098765rerfghbgvfcdsert');
        self::assertEquals('nbvfdswe34567ujko098765rerfghbgvfcdsert', $user->getApiToken());

        $user->setTotpSecret('ertzuio878t6rtdrjfcghvjkiu87');
        self::assertEquals('ertzuio878t6rtdrjfcghvjkiu87', $user->getTotpSecret());

        $user->setPlainApiToken('https://www.gravatar.com/avatar/nbvfdswe34567ujko098765rerfghbgvfcdsert');
        self::assertEquals('https://www.gravatar.com/avatar/nbvfdswe34567ujko098765rerfghbgvfcdsert', $user->getPlainApiToken());

        $user->setTitle('Mr. Code Blaster');
        self::assertEquals('Mr. Code Blaster', $user->getTitle());

        $user->setAccountNumber('A-058375');
        self::assertEquals('A-058375', $user->getAccountNumber());

        self::assertEquals(0, $user->getHolidaysPerYear());
        self::assertFalse($user->hasWorkHourConfiguration());
        self::assertNull($user->getPublicHolidayGroup());
        self::assertFalse($user->hasSupervisor());
        self::assertNull($user->getSupervisor());
    }

    /**
     * @deprecated
     */
    #[Group('legacy')]
    public function testWorkContract(): void
    {
        $user = new User();
        self::assertFalse($user->hasContractSettings());

        self::assertEquals(0, $user->getWorkHoursMonday());
        self::assertEquals(0, $user->getWorkHoursTuesday());
        self::assertEquals(0, $user->getWorkHoursWednesday());
        self::assertEquals(0, $user->getWorkHoursThursday());
        self::assertEquals(0, $user->getWorkHoursFriday());
        self::assertEquals(0, $user->getWorkHoursSaturday());
        self::assertEquals(0, $user->getWorkHoursSunday());
        self::assertFalse($user->hasWorkHourConfiguration());

        $monday = new \DateTime('2023-05-08 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $tuesday = new \DateTime('2023-05-09 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $wednesday = new \DateTime('2023-05-10 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $thursday = new \DateTime('2023-05-11 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $friday = new \DateTime('2023-05-12 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $saturday = new \DateTime('2023-05-13 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $sunday = new \DateTime('2023-05-14 12:00:00', new \DateTimeZone('Europe/Berlin'));

        self::assertFalse($user->isWorkDay($monday));
        self::assertFalse($user->isWorkDay($tuesday));
        self::assertFalse($user->isWorkDay($wednesday));
        self::assertFalse($user->isWorkDay($thursday));
        self::assertFalse($user->isWorkDay($friday));
        self::assertFalse($user->isWorkDay($saturday));
        self::assertFalse($user->isWorkDay($sunday));

        $user->setWorkContractMode(WorkingTimeModeDay::ID);

        $user->setWorkHoursMonday(7200);
        self::assertTrue($user->hasWorkHourConfiguration());
        $user->setWorkHoursTuesday(7300);
        $user->setWorkHoursWednesday(7400);
        $user->setWorkHoursThursday(7500);
        $user->setWorkHoursFriday(7600);
        $user->setWorkHoursSaturday(7700);
        $user->setWorkHoursSunday(7800);
        $user->setHolidaysPerYear(10.7);
        self::assertTrue($user->hasWorkHourConfiguration());
        self::assertTrue($user->hasContractSettings());

        self::assertEquals(7200, $user->getWorkHoursMonday());
        self::assertEquals(7300, $user->getWorkHoursTuesday());
        self::assertEquals(7400, $user->getWorkHoursWednesday());
        self::assertEquals(7500, $user->getWorkHoursThursday());
        self::assertEquals(7600, $user->getWorkHoursFriday());
        self::assertEquals(7700, $user->getWorkHoursSaturday());
        self::assertEquals(7800, $user->getWorkHoursSunday());
        self::assertEquals(10.5, $user->getHolidaysPerYear());

        self::assertEquals(7200, $user->getWorkHoursForDay($monday));
        self::assertEquals(7300, $user->getWorkHoursForDay($tuesday));
        self::assertEquals(7400, $user->getWorkHoursForDay($wednesday));
        self::assertEquals(7500, $user->getWorkHoursForDay($thursday));
        self::assertEquals(7600, $user->getWorkHoursForDay($friday));
        self::assertEquals(7700, $user->getWorkHoursForDay($saturday));
        self::assertEquals(7800, $user->getWorkHoursForDay($sunday));

        self::assertTrue($user->isWorkDay($monday));
        self::assertTrue($user->isWorkDay($tuesday));
        self::assertTrue($user->isWorkDay($wednesday));
        self::assertTrue($user->isWorkDay($thursday));
        self::assertTrue($user->isWorkDay($friday));
        self::assertTrue($user->isWorkDay($saturday));
        self::assertTrue($user->isWorkDay($sunday));

        $user->setPublicHolidayGroup('10');
        self::assertEquals('10', $user->getPublicHolidayGroup());

        $user->setPublicHolidayGroup('DE-NRW');
        self::assertEquals('DE-NRW', $user->getPublicHolidayGroup());

        self::assertNull($user->getWorkStartingDay());
        $workStart = new \DateTimeImmutable('2018-07-23');
        $user->setWorkStartingDay($workStart);
        self::assertEquals($workStart, $user->getWorkStartingDay());

        self::assertNull($user->getLastWorkingDay());
        $workStart = new \DateTimeImmutable('2021-02-13');
        $user->setLastWorkingDay($workStart);
        self::assertEquals($workStart, $user->getLastWorkingDay());
    }

    public function testColor(): void
    {
        $sut = new User();
        self::assertNull($sut->getColor());
        self::assertFalse($sut->hasColor());

        $sut->setColor(Constants::DEFAULT_COLOR);
        self::assertNull($sut->getColor());
        self::assertFalse($sut->hasColor());

        $sut->setUsername('foo test 123');
        self::assertEquals('#a972c9', $sut->getColorSafe());

        $sut->setColor('#000000');
        self::assertEquals('#000000', $sut->getColor());
        self::assertTrue($sut->hasColor());
        self::assertEquals('#000000', $sut->getColorSafe());
    }

    public function testWizards(): void
    {
        $sut = new User();
        // internal name may not be changed
        self::assertNull($sut->getPreferenceValue('__wizards__'));
        self::assertFalse($sut->hasSeenWizard('intro'));
        $sut->setWizardAsSeen('intro');
        self::assertTrue($sut->hasSeenWizard('intro'));
        self::assertNotNull($sut->getPreferenceValue('__wizards__'));
        $sut->setWizardAsSeen('intro');
        self::assertTrue($sut->hasSeenWizard('intro'));
        self::assertFalse($sut->hasSeenWizard('profile'));
        $sut->setWizardAsSeen('profile');
        self::assertTrue($sut->hasSeenWizard('profile'));
    }

    public function testAuth(): void
    {
        $user = new User();

        self::assertEquals(User::AUTH_INTERNAL, $user->getAuth());
        self::assertFalse($user->isLdapUser());
        self::assertFalse($user->isSamlUser());
        self::assertTrue($user->isInternalUser());
        self::assertTrue($user->isPasswordLogin());

        $user->setAuth(User::AUTH_LDAP);
        self::assertEquals(User::AUTH_LDAP, $user->getAuth());
        self::assertTrue($user->isLdapUser());
        self::assertFalse($user->isSamlUser());
        self::assertFalse($user->isInternalUser());
        self::assertTrue($user->isPasswordLogin());

        $user->setAuth(User::AUTH_SAML);
        self::assertEquals(User::AUTH_SAML, $user->getAuth());
        self::assertFalse($user->isLdapUser());
        self::assertTrue($user->isSamlUser());
        self::assertFalse($user->isInternalUser());
        self::assertFalse($user->isPasswordLogin());

        $user->setAuth(User::AUTH_INTERNAL);
        self::assertEquals(User::AUTH_INTERNAL, $user->getAuth());
        self::assertFalse($user->isLdapUser());
        self::assertFalse($user->isSamlUser());
        self::assertTrue($user->isInternalUser());
        self::assertTrue($user->isPasswordLogin());
    }

    public function testSwitchToInternalAuth(): void
    {
        $user = new User();
        $user->setPassword('foo-bar');
        $user->switchToInternalAuth();
        self::assertTrue($user->isInternalUser());
        self::assertEquals('foo-bar', $user->getPassword());

        $user->setAuth(User::AUTH_LDAP);
        $user->setPreferenceValue('ldap_dn', 'uid=foo,ou=users,dc=kimai,dc=org');
        $user->switchToInternalAuth();
        self::assertTrue($user->isInternalUser());
        self::assertEquals(User::AUTH_INTERNAL, $user->getAuth());
        self::assertEquals('', $user->getPassword());
        self::assertNull($user->getPreferenceValue('ldap_dn'));

        $user->setPassword('foo-bar');
        $user->setAuth(User::AUTH_SAML);
        $user->switchToInternalAuth();
        self::assertTrue($user->isInternalUser());
        self::assertEquals('', $user->getPassword());
    }

    public function testSetUnusablePassword(): void
    {
        $user = new User();
        $user->setPassword('hash-of-a-known-password');
        $user->setUnusablePassword();

        self::assertSame('', $user->getPassword());
        $plain = $user->getPlainPassword();
        self::assertNotNull($plain);
        self::assertSame(50, \strlen($plain));

        $user->setUnusablePassword();
        self::assertNotSame($plain, $user->getPlainPassword());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function getAuthChanges(): array
    {
        return [
            'internal stays internal' => [User::AUTH_INTERNAL, User::AUTH_INTERNAL, false],
            'saml stays saml' => [User::AUTH_SAML, User::AUTH_SAML, false],
            'ldap stays ldap' => [User::AUTH_LDAP, User::AUTH_LDAP, false],
            // the password must not be usable for the form login
            'internal to saml' => [User::AUTH_INTERNAL, User::AUTH_SAML, true],
            'internal to ldap' => [User::AUTH_INTERNAL, User::AUTH_LDAP, true],
            'saml to ldap' => [User::AUTH_SAML, User::AUTH_LDAP, true],
            'ldap to saml' => [User::AUTH_LDAP, User::AUTH_SAML, true],
            // a new password has to be set manually
            'saml to internal' => [User::AUTH_SAML, User::AUTH_INTERNAL, true],
            'ldap to internal' => [User::AUTH_LDAP, User::AUTH_INTERNAL, true],
        ];
    }

    #[DataProvider('getAuthChanges')]
    public function testSetAuthInvalidatesPasswordOnChange(string $from, string $to, bool $invalidated): void
    {
        $user = new User();
        $user->setAuth($from);
        $user->setPassword('hash-of-a-known-password');
        $user->setPlainPassword(null);

        $user->setAuth($to);

        self::assertSame($to, $user->getAuth());
        if ($invalidated) {
            self::assertSame('', $user->getPassword());
            self::assertNotEmpty($user->getPlainPassword());
        } else {
            self::assertSame('hash-of-a-known-password', $user->getPassword());
            self::assertNull($user->getPlainPassword());
        }
    }

    public function testSetAuthKeepsPasswordForLegacyInternalUser(): void
    {
        $user = new User();
        $user->setPassword('hash-of-a-known-password');

        // accounts created by old versions might have no auth value, they are internal users
        $property = new \ReflectionProperty(User::class, 'auth');
        $property->setValue($user, null);
        self::assertTrue($user->isInternalUser());

        $user->setAuth(User::AUTH_INTERNAL);
        self::assertSame('hash-of-a-known-password', $user->getPassword());
        self::assertNull($user->getPlainPassword());
    }

    public function testIsExternalMappingAllowed(): void
    {
        $user = new User();

        $allow = [
            'setemail',
            'setavatar',
            'setalias',
            'settitle',
            'settitle',
            'setaccountnumber',
            'setenabled',
            'setlanguage',
            'setlocale',
            'settimezone',
            // these are necessary for LDAP
            'setroles',
            'setusername',
            'setuseridentifier',
        ];

        foreach ($allow as $method) {
            self::assertTrue(method_exists($user, $method), 'Unknown method in denylist: ' . $method);
            self::assertTrue($user->isExternalMappingAllowed($method));
            self::assertTrue($user->isExternalMappingAllowed(strtoupper($method)));
        }

        $deny = [
            'setAuth',
            'setPassword',
            'setPlainPassword',
            'setUnusablePassword',
            'switchToInternalAuth',
            'setApiToken',
            'setPlainApiToken',
            'setConfirmationToken',
            'setTotpSecret',
        ];

        foreach ($deny as $method) {
            self::assertFalse($user->isExternalMappingAllowed($method));
            self::assertFalse($user->isExternalMappingAllowed(strtolower($method)));
        }
    }

    public function testDatetime(): void
    {
        $date = new \DateTime('+1 day');
        $user = new User();
        $user->setRegisteredAt($date);
        self::assertEquals($date, $user->getRegisteredAt());
    }

    public function testPreferences(): void
    {
        $user = new User();
        self::assertNull($user->getPreference('test'));
        self::assertNull($user->getPreferenceValue('test'));
        self::assertEquals('foo', $user->getPreferenceValue('test', 'foo'));

        $preference = new UserPreference('test', 'foobar');
        $user->addPreference($preference);
        self::assertEquals('foobar', $user->getPreferenceValue('test', 'foo'));
        self::assertEquals($preference, $user->getPreference('test'));

        $user->setPreferenceValue('test', 'Hello World');
        self::assertEquals('Hello World', $user->getPreferenceValue('test', 'foo'));

        self::assertNull($user->getPreferenceValue('test2'));
        $user->setPreferenceValue('test2', 'I like rain');
        self::assertEquals('I like rain', $user->getPreferenceValue('test2'));

        $user->setPreferenceValue('export_decimal', true);
        self::assertTrue($user->isExportDecimal());

        $prefs = $user->getPreferences();
        self::assertCount(3, $prefs);

        $preference1 = new UserPreference('_aaaaa', 'bbbbb');
        $user->addPreference($preference1);

        $preference2 = new UserPreference('AAAAAA', 'CCCCCC');
        $user->addPreference($preference2);

        $prefs = $user->getPreferences();
        self::assertCount(5, $prefs);

        $visiblePrefs = $user->getVisiblePreferences();
        self::assertCount(3, $visiblePrefs); // export_decimal and _aaaaa is skipped
        self::assertEquals([$user->getPreference('test'), $user->getPreference('test2'), $preference2], $visiblePrefs);

        self::assertInstanceOf(UserPreference::class, $prefs[0]);
        self::assertEquals('test', $prefs[0]->getName());

        self::assertInstanceOf(UserPreference::class, $prefs[1]);
        self::assertEquals('test2', $prefs[1]->getName());

        self::assertInstanceOf(UserPreference::class, $prefs[2]);
        self::assertEquals('export_decimal', $prefs[2]->getName());
    }

    public function testDisplayName(): void
    {
        $user = new User();

        $user->setUserIdentifier('bar');
        self::assertEquals('bar', $user->getDisplayName());
        self::assertEquals('bar', $user->getUserIdentifier());
        self::assertEquals('bar', (string) $user);

        $user->setAlias('foo');
        self::assertEquals('foo', $user->getAlias());
        self::assertEquals('bar', $user->getUserIdentifier());
        self::assertEquals('foo', $user->getDisplayName());
        self::assertEquals('foo', (string) $user);
    }

    public function testGetUsername(): void
    {
        $user = new User();

        $user->setUserIdentifier('bar');
        self::assertEquals('bar', $user->getDisplayName());
        self::assertEquals('bar', $user->getUserIdentifier());
        self::assertEquals('bar', (string) $user);

        $user->setAlias('foo');
        self::assertEquals('foo', $user->getAlias());
        self::assertEquals('bar', $user->getUserIdentifier());
        self::assertEquals('foo', $user->getDisplayName());
        self::assertEquals('foo', (string) $user);
    }

    public function testGetLocale(): void
    {
        $user = new User();
        self::assertEquals(User::DEFAULT_LANGUAGE, $user->getLocale());

        self::assertEquals('en', $user->getLanguage());
        self::assertEquals('en', $user->getLocale());
        $user->setLanguage('it');
        self::assertEquals('it', $user->getLanguage());
        self::assertEquals('it', $user->getLocale());
        $user->setLocale('de');
        self::assertEquals('it', $user->getLanguage());
        self::assertEquals('de', $user->getLocale());
        $user->setPreferenceValue(UserPreference::LOCALE, 'hu');
        self::assertEquals('it', $user->getLanguage());
        self::assertEquals('hu', $user->getLocale());
    }

    public function testTeams(): void
    {
        $sut = new User();
        $user = new User();
        $team = new Team('foo');
        self::assertEmpty($sut->getTeams());
        self::assertEmpty($team->getUsers());

        $member1 = new TeamMember();
        $member1->setUser($sut);
        $member1->setTeam($team);

        $sut->addMembership($member1);
        self::assertCount(1, $sut->getTeams());
        self::assertSame($team, $sut->getTeams()[0]);
        self::assertSame($sut, $team->getUsers()[0]);
        self::assertTrue($sut->hasTeamAssignment());
        self::assertFalse($sut->hasTeamMember($user));

        $team->addUser($user);
        self::assertTrue($sut->hasTeamMember($user));

        self::assertFalse($sut->isTeamleadOf($team));
        self::assertTrue($sut->isInTeam($team));

        $team2 = new Team('foo');
        self::assertFalse($sut->isInTeam($team2));
        self::assertFalse($sut->isTeamleadOf($team2));
        $team2->addTeamLead($sut);
        self::assertTrue($sut->isTeamleadOf($team2));
        self::assertTrue($sut->isInTeam($team2));

        self::assertTrue($sut->isTeamleadOf($team2));
        $user2 = new User();
        self::assertFalse($sut->isTeamleadOfUser($user2));
        $team2->addUser($user2);
        self::assertTrue($sut->isTeamleadOfUser($user2));

        self::assertCount(2, $sut->getTeams());
        $sut->removeMembership(new TeamMember());
        self::assertCount(2, $sut->getTeams());
        $sut->removeMembership($member1);
        self::assertCount(1, $sut->getTeams());
        self::assertTrue($sut->hasTeamAssignment());
        $team2->removeUser($sut);
        self::assertCount(0, $sut->getTeams());
        self::assertFalse($sut->hasTeamAssignment());
    }

    public function testRoles(): void
    {
        $sut = new User();
        self::assertFalse($sut->canSeeAllData());
        self::assertFalse($sut->isAdmin());
        self::assertFalse($sut->isTeamlead());

        $sut->addRole(User::ROLE_ADMIN);
        self::assertFalse($sut->canSeeAllData());
        self::assertTrue($sut->isAdmin());
        self::assertFalse($sut->isTeamlead());

        $sut->addRole(User::ROLE_TEAMLEAD);
        self::assertTrue($sut->hasTeamleadRole());
        self::assertFalse($sut->canSeeAllData());

        $sut->removeRole(User::ROLE_ADMIN);
        self::assertFalse($sut->canSeeAllData());
        self::assertFalse($sut->isAdmin());

        $sut->addRole(User::ROLE_SUPER_ADMIN);
        self::assertTrue($sut->canSeeAllData());
        self::assertFalse($sut->isAdmin());
        self::assertTrue($sut->isSuperAdmin());

        $sut->removeRole(User::ROLE_SUPER_ADMIN);
        self::assertFalse($sut->canSeeAllData());
        self::assertFalse($sut->isSuperAdmin());
        self::assertTrue($sut->hasTeamleadRole());

        $sut->setSuperAdmin(true);
        self::assertTrue($sut->isSuperAdmin());

        $sut->setSuperAdmin(false);
        self::assertFalse($sut->isSuperAdmin());
    }

    public function testIsAdminRespectsRoleHierarchy(): void
    {
        $sut = new User();

        // a regular user is neither an explicit nor an implicit admin
        self::assertFalse($sut->isAdmin());
        self::assertFalse($sut->isAdmin(true));
        self::assertFalse($sut->isAdmin(false));

        // an explicit admin matches both modes
        $sut->addRole(User::ROLE_ADMIN);
        self::assertTrue($sut->isAdmin());
        self::assertTrue($sut->isAdmin(true));
        self::assertTrue($sut->isAdmin(false));

        // a super admin is implicitly an admin, but not an explicit one
        $sut->removeRole(User::ROLE_ADMIN);
        $sut->addRole(User::ROLE_SUPER_ADMIN);
        self::assertFalse($sut->isAdmin());
        self::assertFalse($sut->isAdmin(true));
        self::assertTrue($sut->isAdmin(false));
    }

    public function testHasTeamleadRoleRespectsRoleHierarchy(): void
    {
        $sut = new User();

        // a regular user has no teamlead role in either mode
        self::assertFalse($sut->hasTeamleadRole());
        self::assertFalse($sut->hasTeamleadRole(true));
        self::assertFalse($sut->hasTeamleadRole(false));

        // an explicit teamlead matches both modes
        $sut->addRole(User::ROLE_TEAMLEAD);
        self::assertTrue($sut->hasTeamleadRole());
        self::assertTrue($sut->hasTeamleadRole(true));
        self::assertTrue($sut->hasTeamleadRole(false));

        // an admin is implicitly a teamlead, but not an explicit one
        $sut->removeRole(User::ROLE_TEAMLEAD);
        $sut->addRole(User::ROLE_ADMIN);
        self::assertFalse($sut->hasTeamleadRole());
        self::assertFalse($sut->hasTeamleadRole(true));
        self::assertTrue($sut->hasTeamleadRole(false));

        // a super admin is implicitly a teamlead as well
        $sut->removeRole(User::ROLE_ADMIN);
        $sut->addRole(User::ROLE_SUPER_ADMIN);
        self::assertFalse($sut->hasTeamleadRole());
        self::assertFalse($sut->hasTeamleadRole(true));
        self::assertTrue($sut->hasTeamleadRole(false));
    }

    public function testCanAssignRole(): void
    {
        $superAdmin = new User();
        $superAdmin->addRole(User::ROLE_SUPER_ADMIN);
        // a super admin may assign every role
        self::assertTrue($superAdmin->canAssignRole(User::ROLE_SUPER_ADMIN));
        self::assertTrue($superAdmin->canAssignRole(User::ROLE_ADMIN));
        self::assertTrue($superAdmin->canAssignRole(User::ROLE_TEAMLEAD));
        self::assertTrue($superAdmin->canAssignRole(User::ROLE_USER));

        $admin = new User();
        $admin->addRole(User::ROLE_ADMIN);
        // an admin may assign admin and below, but not super admin
        self::assertFalse($admin->canAssignRole(User::ROLE_SUPER_ADMIN));
        self::assertTrue($admin->canAssignRole(User::ROLE_ADMIN));
        self::assertTrue($admin->canAssignRole(User::ROLE_TEAMLEAD));
        self::assertTrue($admin->canAssignRole(User::ROLE_USER));

        $teamlead = new User();
        $teamlead->addRole(User::ROLE_TEAMLEAD);
        // a teamlead may assign teamlead and below, but not admin or super admin
        self::assertFalse($teamlead->canAssignRole(User::ROLE_SUPER_ADMIN));
        self::assertFalse($teamlead->canAssignRole(User::ROLE_ADMIN));
        self::assertTrue($teamlead->canAssignRole(User::ROLE_TEAMLEAD));
        self::assertTrue($teamlead->canAssignRole(User::ROLE_USER));

        $user = new User();
        // a regular user may not assign any of the privileged roles
        self::assertFalse($user->canAssignRole(User::ROLE_SUPER_ADMIN));
        self::assertFalse($user->canAssignRole(User::ROLE_ADMIN));
        self::assertFalse($user->canAssignRole(User::ROLE_TEAMLEAD));
        self::assertTrue($user->canAssignRole(User::ROLE_USER));

        // custom roles can be assigned by anyone, and the check is case-insensitive
        self::assertTrue($user->canAssignRole('ROLE_CUSTOM'));
        self::assertTrue($admin->canAssignRole('role_teamlead'));
        self::assertFalse($teamlead->canAssignRole('role_admin'));
    }

    /**
     * This functionality was added, because these fields can be set via external providers (LDAP, SAML) and
     * an invalid length should not result in errors.
     *
     * @see #1562
     */
    public function testMaxLength(): void
    {
        $sut = new User();
        $sut->setAlias('xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx');
        self::assertEquals(60, mb_strlen($sut->getAlias()));
        $sut->setAlias('xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxAAAAA');
        self::assertEquals(60, mb_strlen($sut->getAlias()));
        $sut->setAlias('万政提質打録施熟活者韓症写気当。規談表有部確暑将回優隊見竜能南事。竹阪板府入違護究兵厚能提。済伸知題熱正写場京誉事週在複今徳際供。審利世連手阿量携泉指済像更映刊政病世。熱楽時予資方賀月改洋者職原桜提増脚職。気公誌荒原輝文治察専及唱戦白廃模書。着授健出山力集出止員捉害実載措明国無今。棋出陶供供知機使協物確講最新両。');
        self::assertEquals(60, mb_strlen($sut->getAlias()));
        $sut->setTitle('xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx');
        self::assertEquals(50, mb_strlen($sut->getTitle()));
        $sut->setTitle('xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxAAAAAA');
        self::assertEquals(50, mb_strlen($sut->getTitle()));
    }

    public function testPreferencesCollectionIsCreatedOnBrokenUser(): void
    {
        // this code is only used in some rare edge cases, maybe even only in development ...
        // lets keep it, as it occured during the work on SAML authentication
        $sut = new User();

        $preference = new UserPreference('test', 'foobar');

        $property = new \ReflectionProperty(User::class, 'preferences');
        $property->setAccessible(true);
        $property->setValue($sut, null);

        // make sure that addPreference will work, even if the internal collection was set to null
        $sut->addPreference($preference);

        self::assertEquals('foobar', $sut->getPreferenceValue('test'));
    }

    public function testCanSeeAllData(): void
    {
        $sut = new User();
        $sut->addRole(User::ROLE_USER);
        self::assertFalse($sut->canSeeAllData());
        self::assertTrue($sut->initCanSeeAllData(true));
        self::assertTrue($sut->canSeeAllData());
        self::assertFalse($sut->initCanSeeAllData(true));
    }

    public function testIsRegularUserOnly(): void
    {
        $sut = new User();
        self::assertTrue($sut->isRegularUserOnly());

        $sut->setRoles([User::ROLE_USER]);
        self::assertTrue($sut->isRegularUserOnly());

        $sut->addRole(User::ROLE_TEAMLEAD);
        self::assertFalse($sut->isRegularUserOnly());

        $sut->removeRole(User::ROLE_TEAMLEAD);
        self::assertTrue($sut->isRegularUserOnly());
    }

    /**
     * @deprecated
     */
    #[Group('legacy')]
    public function testCanSeeUserGrantsAccessForTeamleadToRegularUserWithoutTeam(): void
    {
        $requester = new User();
        $requester->setRoles([User::ROLE_TEAMLEAD]);

        $subject = self::userWithId(1);
        $subject->setEnabled(true);

        self::assertTrue($subject->isRegularUserOnly());
        self::assertSame([], $subject->getTeams());
        self::assertTrue($requester->canSeeUser($subject));
    }

    /**
     * @deprecated
     */
    #[Group('legacy')]
    public function testCanSeeUserDeniesTeamleadFallbackForRegularUserWithTeam(): void
    {
        $requester = new User();
        $requester->setRoles([User::ROLE_TEAMLEAD]);

        $subject = self::userWithId(1);
        $subject->setEnabled(true);
        (new Team('Support'))->addUser($subject);

        self::assertTrue($subject->isRegularUserOnly());
        self::assertNotSame([], $subject->getTeams());
        self::assertFalse($requester->canSeeUser($subject));
    }

    /**
     * @deprecated
     */
    #[Group('legacy')]
    public function testCanSeeUserDeniesTeamleadFallbackForNonRegularUserWithoutTeam(): void
    {
        $requester = new User();
        $requester->setRoles([User::ROLE_TEAMLEAD]);

        $subject = self::userWithId(1);
        $subject->setEnabled(true);
        $subject->addRole(User::ROLE_ADMIN);

        self::assertFalse($subject->isRegularUserOnly());
        self::assertSame([], $subject->getTeams());
        self::assertFalse($requester->canSeeUser($subject));
    }

    public function testSystemAccount(): void
    {
        $sut = new User();
        self::assertFalse($sut->isSystemAccount());
        $sut->setSystemAccount(true);
        self::assertTrue($sut->isSystemAccount());
        $sut->setSystemAccount(false);
        self::assertFalse($sut->isSystemAccount());
    }

    public function testExportAnnotations(): void
    {
        $sut = new AnnotationExtractor();

        $columns = $sut->extract(User::class);

        self::assertIsArray($columns);

        $expected = [
            ['id', 'integer'],
            ['username', 'string'],
            ['alias', 'string'],
            ['title', 'string'],
            ['email', 'string'],
            ['lastLogin', 'datetime'],
            ['language', 'string'],
            ['timezone', 'string'],
            ['active', 'boolean'],
            ['profile.registration_date', 'datetime'],
            ['roles', 'array'],
            ['color', 'string'],
            ['account_number', 'string'],
        ];

        self::assertCount(\count($expected), $columns);

        foreach ($columns as $column) {
            self::assertInstanceOf(ColumnDefinition::class, $column);
        }

        $i = 0;

        foreach ($expected as $item) {
            $column = $columns[$i++];
            self::assertEquals($item[0], $column->getLabel());
            self::assertEquals($item[1], $column->getType());
        }
    }

    public function testEqualsTo(): void
    {
        $sut = new User();
        $sut->setUserIdentifier('foo');

        $user = new TestUserEntity();
        self::assertFalse($sut->isEqualTo($user));

        $sut2 = clone $sut;
        self::assertTrue($sut->isEqualTo($sut));
        self::assertTrue($sut->isEqualTo($sut2));
        self::assertTrue($sut2->isEqualTo($sut));

        $sut->setPassword('sdfsdfsdfsdf');
        self::assertFalse($sut->isEqualTo($sut2));
        self::assertFalse($sut2->isEqualTo($sut));

        $sut2->setPassword('sdfsdfsdfsdf');
        self::assertTrue($sut->isEqualTo($sut2));
        self::assertTrue($sut2->isEqualTo($sut));

        $sut->setUserIdentifier('12345678');
        self::assertFalse($sut->isEqualTo($sut2));
        self::assertFalse($sut2->isEqualTo($sut));

        $sut2->setUserIdentifier('12345678');
        self::assertTrue($sut->isEqualTo($sut2));
        self::assertTrue($sut2->isEqualTo($sut));

        self::assertFalse($sut->isEnabled());
        $sut->setEnabled(true);
        self::assertFalse($sut->isEqualTo($sut2));
        self::assertFalse($sut2->isEqualTo($sut));
        $sut2->setEnabled(true);
        self::assertTrue($sut->isEqualTo($sut2));
        self::assertTrue($sut2->isEqualTo($sut));

        // a reset security signature invalidates existing sessions
        $sut->resetSecuritySignature();
        self::assertFalse($sut->isEqualTo($sut2));
        self::assertFalse($sut2->isEqualTo($sut));
        $sut2 = clone $sut;
        self::assertTrue($sut->isEqualTo($sut2));
        self::assertTrue($sut2->isEqualTo($sut));
    }

    public function testSerialize(): void
    {
        $sut = new User();
        $sut->setPassword('ABC-1234567890');
        $sut->setUserIdentifier('foo-BAR');
        $sut->setEmail('hello@world.com');
        $sut->setEnabled(false);
        $sut->resetSecuritySignature();

        $data = serialize($sut);

        $expected = [
            'foo-BAR',
            false,
            null,
            'hello@world.com',
            $sut->getSignatureDate(),
        ];

        /** @var User $unserialized */
        $unserialized = unserialize($data);

        $actual = [
            $unserialized->getUserIdentifier(),
            $unserialized->isEnabled(),
            $unserialized->getId(),
            $unserialized->getEmail(),
            $unserialized->getSignatureDate(),
        ];

        self::assertEquals($expected, $actual);
        self::assertTrue($sut->isEqualTo($unserialized));
    }

    /**
     * Sessions created before the signature date was serialized must stay valid.
     */
    public function testUnserializeWithoutSignatureDate(): void
    {
        $sut = new User();
        $sut->__unserialize([
            'id' => 1,
            'username' => 'foo-BAR',
            'enabled' => true,
            'email' => 'hello@world.com',
            'password' => 'ABC-1234567890',
        ]);

        self::assertEquals('', $sut->getSignatureDate());
    }

    public function testTeamMemberships(): void
    {
        $team = new Team('Foo');

        $member = new TeamMember();
        $member->setTeam($team);

        $member2 = new TeamMember();
        $member2->setUser(new User());
        $member2->setTeam($team);

        $sut = new User();
        self::assertFalse($sut->isTeamleadOf($team));
        self::assertFalse($sut->isTeamlead());
        self::assertCount(0, $sut->getMemberships());
        self::assertFalse($sut->hasMembership($member));
        $sut->removeMembership($member);
        $sut->removeMembership($member2);
        $sut->addMembership($member);
        self::assertCount(1, $sut->getMemberships());
        $sut->removeMembership($member2);
        self::assertCount(1, $sut->getMemberships());
        $sut->removeMembership($member);
        self::assertCount(0, $sut->getMemberships());

        self::assertFalse($sut->isTeamleadOf($team));

        $member = new TeamMember();
        $member->setTeam($team);

        $sut->addMembership($member);
        self::assertCount(1, $sut->getMemberships());
        self::assertFalse($sut->isTeamleadOf($team));

        $member->setTeamlead(true);
        self::assertTrue($sut->isTeamleadOf($team));

        $member21 = new TeamMember();
        $member21->setTeam($team);

        self::assertNull($member21->getUser());
        // this will not be added, because $team is already assigned
        $sut->addMembership($member21);

        self::assertCount(1, $sut->getMemberships());
        self::assertSame($sut, $member21->getUser());

        $sut->addTeam(new Team('foo'));
        self::assertCount(2, $sut->getTeams());
        self::assertCount(2, $sut->getMemberships());

        $sut->removeTeam($team);
        self::assertCount(1, $sut->getMemberships());
    }

    public function testTeamMembershipsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $sut = new User();
        $member = new TeamMember();
        $member->setUser(new User());
        $sut->addMembership($member);
    }

    public function testSupervisor(): void
    {
        $user = new User();
        self::assertFalse($user->hasSupervisor());
        self::assertNull($user->getSupervisor());

        $supervisor = new User();
        $supervisor->setTitle('Cool boss');

        $user->setSupervisor($supervisor);
        self::assertTrue($user->hasSupervisor());
        self::assertNotNull($user->getSupervisor());
        self::assertSame($supervisor, $user->getSupervisor());
    }

    #[Group('legacy')]
    public function testLastLogin(): void
    {
        $dateTime = new \DateTime('now', new \DateTimeZone('UTC'));

        $user = new User();
        $user->setTimezone('Europe/Berlin');

        $lastLogin = $user->getLastLogin();
        self::assertNull($lastLogin);
        $user->setLastLogin($dateTime); // @phpstan-ignore method.deprecated

        $lastLogin = $user->getLastLogin();
        self::assertNotNull($lastLogin);
        self::assertInstanceOf(\DateTime::class, $lastLogin);
        self::assertEquals('Europe/Berlin', $lastLogin->getTimezone()->getName());
    }

    public function testPasswordResetLink(): void
    {
        $sut = new User();
        self::assertFalse($sut->isPasswordResetLink('abc'));

        $sut->markPasswordResetLink('/en/auth/link/check?user=foo&expires=1234&hash=abc');
        self::assertTrue($sut->isPasswordResetLink('abc'));
        self::assertFalse($sut->isPasswordResetLink('abd'));
        self::assertFalse($sut->isPasswordResetLink(''));
        // the hash is not stored in plain text
        self::assertNotEquals('abc', $sut->getPreferenceValue(User::PREFERENCE_PASSWORD_RESET_LINK));

        // the link is used up when the reset is required (link consumed or admin) ...
        $sut->setRequiresPasswordReset(true);
        self::assertFalse($sut->isPasswordResetLink('abc'));

        // ... and when the password was changed
        $sut->markPasswordResetLink('http://localhost/en/auth/link/check?user=foo&expires=1234&hash=abc');
        self::assertTrue($sut->isPasswordResetLink('abc'));
        $sut->setRequiresPasswordReset(false);
        self::assertFalse($sut->isPasswordResetLink('abc'));
    }

    public function testMarkPasswordResetLinkWithoutHash(): void
    {
        $sut = new User();
        $this->expectException(\RuntimeException::class);
        $sut->markPasswordResetLink('/en/auth/link/check?user=foo&expires=1234');
    }

    public function testIsPasswordRequestNonExpiredIsTimezoneIndependent(): void
    {
        $user = new User();
        $user->setTimezone('Europe/Vienna');
        $user->markPasswordRequested();

        self::assertTrue($user->isPasswordRequestNonExpired(3600));
        self::assertTrue($user->isPasswordRequestNonExpired(7200));

        $user->setTimezone('America/Los_Angeles');

        self::assertTrue($user->isPasswordRequestNonExpired(3600));
        self::assertTrue($user->isPasswordRequestNonExpired(7200));
    }

    public function testTotpAuthentication(): void
    {
        $user = new User();
        $user->setUserIdentifier('foo');
        self::assertFalse($user->isTotpAuthenticationEnabled());
        self::assertSame('foo', $user->getTotpAuthenticationUsername());

        $user->setTotpSecret('JBSWY3DPEHPK3PXP');
        $user->enableTotpAuthentication();
        self::assertTrue($user->isTotpAuthenticationEnabled());
        self::assertTrue($user->hasTotpSecret());

        $config = $user->getTotpAuthenticationConfiguration();
        self::assertSame('JBSWY3DPEHPK3PXP', $config->getSecret());
        self::assertSame(TotpConfiguration::ALGORITHM_SHA1, $config->getAlgorithm());
        self::assertSame(30, $config->getPeriod());
        self::assertSame(6, $config->getDigits());

        // deactivation removes the secret, so a re-activation requires a new one
        $user->disableTotpAuthentication();
        self::assertFalse($user->isTotpAuthenticationEnabled());
        self::assertFalse($user->hasTotpSecret());
        self::assertNull($user->getTotpSecret());
    }

    public function testCreateTotpAuthenticationConfiguration(): void
    {
        $user = new User();
        $user->setTotpSecret('JBSWY3DPEHPK3PXP');

        $config = $user->createTotpAuthenticationConfiguration('KRSXG5CTMVRXEZLU');
        self::assertSame('KRSXG5CTMVRXEZLU', $config->getSecret());
        self::assertSame(TotpConfiguration::ALGORITHM_SHA1, $config->getAlgorithm());
        self::assertSame(30, $config->getPeriod());
        self::assertSame(6, $config->getDigits());

        // the given secret must not be stored in the user
        self::assertSame('JBSWY3DPEHPK3PXP', $user->getTotpSecret());
        self::assertEquals($user->getTotpAuthenticationConfiguration(), $user->createTotpAuthenticationConfiguration('JBSWY3DPEHPK3PXP'));
    }

    public function testGetTotpAuthenticationConfigurationWithoutSecret(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot create TOTP configuration, user has no TOTP secret');

        (new User())->getTotpAuthenticationConfiguration();
    }

    public function testSignatureDate(): void
    {
        $user = new User();

        self::assertEquals('', $user->getSignatureDate());
        $user->resetSecuritySignature();
        // shortest possible result: 2026-05-31T01:18:19Z
        self::assertGreaterThanOrEqual(20, \strlen($user->getSignatureDate()));
        // always UTC, independent of the users timezone: the value must not change when loaded from the database
        self::assertStringEndsWith('+00:00', $user->getSignatureDate());
    }

    private static function userWithId(int $id): User
    {
        $user = new User();
        $reflection = new \ReflectionClass($user);
        $property = $reflection->getProperty('id');
        $property->setAccessible(true);
        $property->setValue($user, $id);

        return $user;
    }
}
