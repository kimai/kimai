<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller;

use App\DataFixtures\UserFixtures;
use App\Entity\AccessToken;
use App\Entity\Role;
use App\Entity\RolePermission;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Repository\AccessTokenRepository;
use App\Tests\DataFixtures\TeamFixtures;
use App\Tests\DataFixtures\TimesheetFixtures;
use App\Tests\TeamRestrictedTimesheetTrait;
use App\User\PermissionService;
use App\User\UserService;
use App\WorkingTime\Mode\WorkingTimeModeDay;
use Laminas\Ldap\Ldap;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

#[Group('integration')]
class ProfileControllerTest extends AbstractControllerBaseTestCase
{
    use TeamRestrictedTimesheetTrait;

    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/profile/' . UserFixtures::USERNAME_USER);
    }

    public function testMyProfileActionRedirects(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->request($client, '/profile/');
        $this->assertIsRedirect($client, '/en/profile/' . UserFixtures::USERNAME_USER);
    }

    public function testIndexActionWithoutData(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER);
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasProfileBox($client, 'John Doe');
        $this->assertHasAboutMeBox($client, UserFixtures::USERNAME_USER);

        $content = $client->getResponse()->getContent();
        $year = (new \DateTime())->format('Y');
        self::assertStringContainsString('<h3 class="card-title">' . $year, $content);
        self::assertStringContainsString('new Chart(', $content);
        self::assertStringContainsString('<canvas id="userProfileChart' . $year . '"', $content);
    }

    public function testIndexAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $dates = [
            new \DateTime('2018-06-13'),
            new \DateTime('2021-10-20'),
        ];

        foreach ($dates as $start) {
            $fixture = new TimesheetFixtures();
            $fixture->setAmount(10);
            $fixture->setUser($this->getUserByRole(User::ROLE_USER));
            $fixture->setStartDate($start);
            $this->importFixture($fixture);
        }

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER);
        self::assertTrue($client->getResponse()->isSuccessful());
        $content = $client->getResponse()->getContent();

        foreach ($dates as $start) {
            $year = $start->format('Y');
            self::assertStringContainsString('<h3 class="card-title">' . $year, $content);
            self::assertStringContainsString('<canvas id="userProfileChart' . $year . '"', $content);
        }

        $this->assertHasProfileBox($client, 'John Doe');
        $this->assertHasAboutMeBox($client, UserFixtures::USERNAME_USER);
    }

    /**
     * A teamlead who may open the profile of his team members must not see statistics, which include
     * their records for projects and activities that are limited to teams he is not part of.
     */
    public function testIndexActionHidesRecordsOfForeignTeams(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        // teamleads cannot see other profiles by default
        $role = (new Role())->setName(User::ROLE_TEAMLEAD);
        $em = $this->getEntityManager();
        $em->persist($role);
        $em->flush();
        /** @var PermissionService $permissionService */
        $permissionService = $this->getPrivateService(PermissionService::class);
        $permissionService->saveRolePermission((new RolePermission())->setRole($role)->setPermission('view_other_profile')->setAllowed(true));

        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();

        $this->request($client, '/profile/' . $member->getUserIdentifier());
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertEquals('1:00', $this->getProfileTotalDuration($client));

        // users always see all of their own records
        $this->request($client, '/profile/' . $teamlead->getUserIdentifier());
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertEquals('1:00', $this->getProfileTotalDuration($client));
    }

    /**
     * Control for testIndexActionHidesRecordsOfForeignTeams(): users with the
     * permission to see all data are not limited.
     */
    public function testIndexActionShowsRecordsOfForeignTeamsToAdmin(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        [$teamlead, $member] = $this->createTeamRestrictedTimesheets();

        $this->request($client, '/profile/' . $member->getUserIdentifier());
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertEquals('3:00', $this->getProfileTotalDuration($client));
    }

    private function getProfileTotalDuration(HttpKernelBrowser $client): string
    {
        $node = $client->getCrawler()->filterXPath("//div[@class='datagrid-item'][div[@class='datagrid-title' and normalize-space(text())='Total']]/div[@class='datagrid-content']");
        self::assertEquals(1, $node->count());

        return trim($node->text());
    }

    protected function assertHasProfileBox(HttpKernelBrowser $client, string $username): void
    {
        $profileBox = $client->getCrawler()->filter('div.box-user-profile');
        self::assertEquals(1, $profileBox->count());
        $profileAvatar = $profileBox->filter('span.avatar');
        self::assertEquals(1, $profileAvatar->count());
    }

    protected function assertHasAboutMeBox(HttpKernelBrowser $client, string $username): void
    {
        $content = $client->getResponse()->getContent();

        self::assertStringContainsString('<div class="datagrid-content">' . $username . '</div>', $content);
    }

    public static function getTabTestData(): array
    {
        return [
            [User::ROLE_USER, UserFixtures::USERNAME_USER],
            [User::ROLE_SUPER_ADMIN, UserFixtures::USERNAME_SUPER_ADMIN],
        ];
    }

    #[DataProvider('getTabTestData')]
    public function testEditActionTabs($role, $username): void
    {
        $client = $this->getClientForAuthenticatedUser($role);
        $this->request($client, '/profile/' . $username . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testIndexActionWithDifferentUsername(): void
    {
        $client = $this->getClientForAuthenticatedUser();
        $this->request($client, '/profile/' . UserFixtures::USERNAME_TEAMLEAD);
        self::assertFalse($client->getResponse()->isSuccessful());
    }

    public function testIndexActionWithNumericUsername(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        // numeric usernames are valid, even if they exceed the range of an entity ID
        $user = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $this->getEntityManager()
            ->createQuery('UPDATE App\Entity\User u SET u.username = :username WHERE u.id = :id')
            ->execute(['username' => '3100000000', 'id' => $user->getId()]);

        $this->request($client, '/profile/3100000000');
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testEditAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');

        /** @var User $user */
        $user = $this->getUserByRole(User::ROLE_USER);

        self::assertEquals(UserFixtures::USERNAME_USER, $user->getUserIdentifier());
        self::assertEquals('John Doe', $user->getAlias());
        self::assertEquals('Developer', $user->getTitle());
        self::assertEquals('john_user@example.com', $user->getEmail());
        self::assertTrue($user->isEnabled());

        $form = $client->getCrawler()->filter('form[name=user_edit]')->form();
        $client->submit($form, [
            'user_edit' => [
                'alias' => 'Johnny',
                'title' => 'Code Monkey',
                'email' => 'updated@example.com',
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/edit'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasFlashSuccess($client);

        $user = $this->getUserByRole(User::ROLE_USER);

        self::assertEquals(UserFixtures::USERNAME_USER, $user->getUserIdentifier());
        self::assertEquals('Johnny', $user->getAlias());
        self::assertEquals('Code Monkey', $user->getTitle());
        self::assertEquals('updated@example.com', $user->getEmail());
        self::assertTrue($user->isEnabled());
    }

    /**
     * A stolen remember-me cookie must not be usable to change the email address, which would allow
     * to take over the account with the password reset function.
     */
    #[DataProvider('getEditActionRequiresFullAuthenticationData')]
    public function testEditActionRequiresFullAuthentication(string $loginUsername, string $profileUsername): void
    {
        $email = $this->loadUserFromDatabase($profileUsername)->getEmail();
        self::ensureKernelShutdown();

        $client = $this->getClientWithRememberedSession($loginUsername);

        $this->assertPageRequiresFullAuthentication($client, '/profile/' . $profileUsername . '/edit', ['user_edit' => ['email' => 'attacker@example.com']]);

        $this->getEntityManager()->clear();
        self::assertSame($email, $this->loadUserFromDatabase($profileUsername)->getEmail());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getEditActionRequiresFullAuthenticationData(): iterable
    {
        yield 'own profile' => [UserFixtures::USERNAME_USER, UserFixtures::USERNAME_USER];
        yield 'own profile as super-admin' => [UserFixtures::USERNAME_SUPER_ADMIN, UserFixtures::USERNAME_SUPER_ADMIN];
        yield 'other profile as super-admin' => [UserFixtures::USERNAME_SUPER_ADMIN, UserFixtures::USERNAME_USER];
    }

    /**
     * The remembered user can edit the profile after entering the password on the unlock page.
     */
    public function testEditActionIsAccessibleAfterUnlockingRememberedSession(): void
    {
        $client = $this->getClientWithRememberedSession(UserFixtures::USERNAME_USER);
        $url = '/profile/' . UserFixtures::USERNAME_USER . '/edit';

        $this->request($client, $url);
        $this->assertIsRedirect($client, '/login');
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $client->submit($client->getCrawler()->filter('body form')->form(), [
            '_password' => UserFixtures::DEFAULT_PASSWORD,
        ]);
        self::assertResponseRedirects();

        $this->request($client, $url);
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertCount(1, $client->getCrawler()->filter('form[name=user_edit]'));
    }

    public function testEditActionCannotChangeSystemAccountAndPasswordResetOnOwnProfile(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');

        $node = $client->getCrawler()->filter('form[name=user_edit]');
        self::assertCount(0, $node->filter('#user_edit_systemAccount'));
        self::assertCount(0, $node->filter('#user_edit_requiresPasswordReset'));

        $form = $node->form();
        $values = $form->getPhpValues();
        $values['user_edit']['systemAccount'] = '1';
        $values['user_edit']['requiresPasswordReset'] = '0';
        $client->request($form->getMethod(), $form->getUri(), $values);

        // the form is rejected because of the extra fields
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertStringContainsString('This form should not contain extra fields.', (string) $client->getResponse()->getContent());

        $this->getEntityManager()->clear();
        $user = $this->loadUserFromDatabase(UserFixtures::USERNAME_USER);
        self::assertFalse($user->isSystemAccount());
    }

    public function testEditActionWithSystemAccountAndPasswordReset(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');

        $node = $client->getCrawler()->filter('form[name=user_edit]');
        self::assertCount(1, $node->filter('#user_edit_systemAccount'));
        self::assertCount(1, $node->filter('#user_edit_requiresPasswordReset'));

        $form = $node->form();
        $client->submit($form, [
            'user_edit' => [
                'systemAccount' => '1',
                'requiresPasswordReset' => '1',
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/edit'));

        $this->getEntityManager()->clear();
        $user = $this->loadUserFromDatabase(UserFixtures::USERNAME_USER);
        self::assertTrue($user->isSystemAccount());
        self::assertTrue($user->requiresPasswordReset());
    }

    public function testEditActionWithActiveFlag(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');

        $form = $client->getCrawler()->filter('form[name=user_edit]')->form();
        $client->submit($form, [
            'user_edit' => [
                'alias' => 'Johnny',
                'title' => 'Code Monkey',
                'email' => 'updated@example.com',
                'enabled' => false,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/edit'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasFlashSuccess($client);

        $user = $this->getUserByRole(User::ROLE_USER);

        self::assertEquals(UserFixtures::USERNAME_USER, $user->getUserIdentifier());
        self::assertEquals('Johnny', $user->getAlias());
        self::assertEquals('Code Monkey', $user->getTitle());
        self::assertEquals('updated@example.com', $user->getEmail());
        self::assertFalse($user->isEnabled());
    }

    /**
     * Change the system configuration before calling this method: saving the user loads the configuration,
     * which is then kept until the kernel is rebooted (after the first request).
     */
    private function prepareLdapUser(string $username): void
    {
        $user = $this->loadUserFromDatabase($username);
        $user->setAuth(User::AUTH_LDAP);
        $user->setPreferenceValue('ldap_dn', 'uid=' . $username . ',ou=users,dc=kimai,dc=org');
        // like the LDAP login: the UserService hashes the random password, which was set by setAuth()
        /** @var UserService $userService */
        $userService = self::getContainer()->get(UserService::class);
        $userService->updateUser($user);
    }

    public function testEditActionHidesAuthWithoutSystemConfiguration(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        // the setting itself is ignored as long as neither LDAP nor SAML is active
        $this->setSystemConfiguration('user.auth_change', true);
        $this->prepareLdapUser(UserFixtures::USERNAME_USER);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');
        self::assertCount(0, $client->getCrawler()->filter('form[name=user_edit] #user_edit_auth'));

        $this->setSystemConfiguration('user.auth_change', false);
        $this->setSystemConfiguration('ldap.activate', true);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');
        self::assertCount(0, $client->getCrawler()->filter('form[name=user_edit] #user_edit_auth'));
    }

    public function testEditActionHidesAuthForAdmin(): void
    {
        if (!class_exists(Ldap::class)) {
            $this->markTestSkipped('LDAP is not installed');
        }

        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->grantPermissionToAdmin('edit_other_profile');
        $this->setSystemConfiguration('ldap.activate', true);
        $this->setSystemConfiguration('user.auth_change', true);
        $this->prepareLdapUser(UserFixtures::USERNAME_USER);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertCount(0, $client->getCrawler()->filter('form[name=user_edit] #user_edit_auth'));
    }

    public function testEditActionHidesAuthForInternalUser(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.auth_change', true);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertCount(0, $client->getCrawler()->filter('form[name=user_edit] #user_edit_auth'));
    }

    public function testEditActionSwitchesLdapUserToInternal(): void
    {
        if (!class_exists(Ldap::class)) {
            $this->markTestSkipped('LDAP is not installed');
        }

        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->setSystemConfiguration('ldap.activate', true);
        $this->setSystemConfiguration('user.auth_change', true);
        $this->prepareLdapUser(UserFixtures::USERNAME_USER);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');
        $node = $client->getCrawler()->filter('form[name=user_edit]');
        self::assertCount(1, $node->filter('#user_edit_auth'));
        // only the current authentication and the internal one can be selected
        self::assertCount(2, $node->filter('#user_edit_auth option'));

        $form = $node->form();
        $client->submit($form, [
            'user_edit' => [
                'auth' => User::AUTH_INTERNAL,
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/edit'));

        $this->getEntityManager()->clear();
        $user = $this->loadUserFromDatabase(UserFixtures::USERNAME_USER);
        self::assertTrue($user->isInternalUser());
        self::assertEquals('', $user->getPassword());
        self::assertNull($user->getPreferenceValue('ldap_dn'));
    }

    public function testEditActionCannotSwitchToOtherAuth(): void
    {
        if (!class_exists(Ldap::class)) {
            $this->markTestSkipped('LDAP is not installed');
        }

        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->setSystemConfiguration('ldap.activate', true);
        $this->setSystemConfiguration('user.auth_change', true);
        $this->prepareLdapUser(UserFixtures::USERNAME_USER);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/edit');
        $form = $client->getCrawler()->filter('form[name=user_edit]')->form();
        $values = $form->getPhpValues();
        $values['user_edit']['auth'] = User::AUTH_SAML;
        $client->request($form->getMethod(), $form->getUri(), $values);

        self::assertTrue($client->getResponse()->isSuccessful());

        $this->getEntityManager()->clear();
        $user = $this->loadUserFromDatabase(UserFixtures::USERNAME_USER);
        self::assertTrue($user->isLdapUser());
        self::assertNotEmpty($user->getPassword());
    }

    public function testPasswordAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/password');

        /** @var User $user */
        $user = $this->getUserByRole(User::ROLE_USER);

        /** @var PasswordHasherFactoryInterface $passwordEncoder */
        $passwordEncoder = self::getContainer()->get('security.password_hasher_factory');

        self::assertTrue($passwordEncoder->getPasswordHasher($user)->verify($user->getPassword(), UserFixtures::DEFAULT_PASSWORD));
        self::assertFalse($passwordEncoder->getPasswordHasher($user)->verify($user->getPassword(), 'test123'));
        self::assertEquals(UserFixtures::USERNAME_USER, $user->getUserIdentifier());

        $form = $client->getCrawler()->filter('form[name=user_password]')->form();
        $client->submit($form, [
            'user_password' => [
                'currentPassword' => UserFixtures::DEFAULT_PASSWORD,
                'plainPassword' => [
                    'first' => 'test1234',
                    'second' => 'test1234',
                ]
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/password'));
        // cannot follow redirect here, because the password was changed and the user/password registered in the client
        // are the old ones, so following the redirect would fail with "Unauthorized".

        $user = $this->getUserByRole(User::ROLE_USER);
        self::assertFalse($passwordEncoder->getPasswordHasher($user)->verify($user->getPassword(), UserFixtures::DEFAULT_PASSWORD));
        self::assertTrue($passwordEncoder->getPasswordHasher($user)->verify($user->getPassword(), 'test1234'));
    }

    public function testPasswordActionFailsIfPasswordLengthToShort(): void
    {
        $this->assertFormHasValidationError(
            User::ROLE_USER,
            '/profile/' . UserFixtures::USERNAME_USER . '/password',
            'form[name=user_password]',
            [
                'user_password' => [
                    'currentPassword' => UserFixtures::DEFAULT_PASSWORD,
                    'plainPassword' => [
                        'first' => 'abcdef1',
                        'second' => 'abcdef1',
                    ]
                ]
            ],
            ['#user_password_plainPassword_first']
        );
    }

    public function testPasswordActionFailsWithWrongCurrentPassword(): void
    {
        $this->assertFormHasValidationError(
            User::ROLE_USER,
            '/profile/' . UserFixtures::USERNAME_USER . '/password',
            'form[name=user_password]',
            [
                'user_password' => [
                    'currentPassword' => 'wrong-password',
                    'plainPassword' => [
                        'first' => 'test1234',
                        'second' => 'test1234',
                    ]
                ]
            ],
            ['#user_password_currentPassword']
        );
    }

    public function testPasswordActionFailsWithoutCurrentPassword(): void
    {
        $this->assertFormHasValidationError(
            User::ROLE_USER,
            '/profile/' . UserFixtures::USERNAME_USER . '/password',
            'form[name=user_password]',
            [
                'user_password' => [
                    'currentPassword' => '',
                    'plainPassword' => [
                        'first' => 'test1234',
                        'second' => 'test1234',
                    ]
                ]
            ],
            ['#user_password_currentPassword']
        );
    }

    public function testPasswordActionFailsIfNewPasswordIsCurrentPassword(): void
    {
        $this->assertFormHasValidationError(
            User::ROLE_USER,
            '/profile/' . UserFixtures::USERNAME_USER . '/password',
            'form[name=user_password]',
            [
                'user_password' => [
                    'currentPassword' => UserFixtures::DEFAULT_PASSWORD,
                    'plainPassword' => [
                        'first' => UserFixtures::DEFAULT_PASSWORD,
                        'second' => UserFixtures::DEFAULT_PASSWORD,
                    ]
                ]
            ],
            ['#user_password_plainPassword_first']
        );
    }

    public function testPasswordActionForOtherUserDoesNotCheckCurrentPassword(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/password');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('form[name=user_password]')->form();
        self::assertFalse($form->has('user_password[currentPassword]'));

        // re-using the current password is allowed, the result must not reveal the current password of other users
        $client->submit($form, [
            'user_password' => [
                'plainPassword' => [
                    'first' => UserFixtures::DEFAULT_PASSWORD,
                    'second' => UserFixtures::DEFAULT_PASSWORD,
                ]
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/password'));
    }

    public function testCreateAccessToken(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $user = $this->getUserByRole(User::ROLE_USER);

        /** @var AccessTokenRepository $tokenRepository */
        $tokenRepository = self::getContainer()->get(AccessTokenRepository::class);
        $tokens = $tokenRepository->findForUser($user);
        self::assertCount(1, $tokens);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/create-access-token');

        $form = $client->getCrawler()->filter('form[name=access_token_form]')->form();
        $client->submit($form, [
            'access_token_form' => [
                'name' => 'Demo',
                'expiresAt' => ''
            ]
        ]);

        // if you follow this redirect, the info will not be shown
        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/api-token?hide-token=1'));

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/api-token');
        self::assertTrue($client->getResponse()->isSuccessful());

        $crawler = $client->getCrawler();
        $block = $crawler->filter('div.codeblock');
        self::assertEquals(1, $block->count());
        $copy = $crawler->filter('div.codeblock-copy');
        self::assertEquals(1, $copy->count());
        $code = $block->filter('pre code');
        self::assertEquals(1, $code->count());

        $tokens = $tokenRepository->findForUser($user);
        self::assertCount(2, $tokens);
        self::assertEquals('Demo', $tokens[1]->getName());
        // only the hash is stored, the plain token is shown once and can be used for the lookup
        $plainToken = $code->innerText();
        self::assertStringStartsWith(AccessToken::TOKEN_PREFIX, $plainToken);
        self::assertNotEquals($plainToken, $tokens[1]->getTokenHash());
        self::assertEquals(AccessToken::hashToken($plainToken), $tokens[1]->getTokenHash());
        self::assertEquals($tokens[1]->getId(), $tokenRepository->findByToken($plainToken)?->getId());

        // the base URL for manual configuration, the QR code contains it without the "/api" suffix
        self::assertStringContainsString('URL: http://localhost/api', $crawler->text());

        // the QR code is only rendered together with the one-time token display
        self::assertEquals(1, $crawler->filter('img[src^="data:image/png"]')->count());

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/api-token');
        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertEquals(0, $client->getCrawler()->filter('img[src^="data:image/png"]')->count());
    }

    public function testRolesActionIsSecured(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/roles');
        self::assertFalse($client->getResponse()->isSuccessful());
    }

    /**
     * A lower-privileged actor must not be able to edit the roles of a user who holds a role the
     * actor cannot assign - otherwise they could strip that higher role from the subject.
     *
     * Setup mirrors an installation that granted "roles_other_profile" to ROLE_ADMIN. As ROLE_ADMIN
     * also has "view_all_data", such an admin passes the general profile access check, but the
     * UserVoter must still deny access to a super admin's roles form.
     */
    public function testRolesActionDeniesEditingHigherPrivilegedUser(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->grantRolesOtherProfileToAdmin();

        // the target is a super admin, a role the admin may not assign
        $target = $this->getUserByRole(User::ROLE_SUPER_ADMIN);
        self::assertContains(User::ROLE_SUPER_ADMIN, $target->getRoles());

        $this->request($client, '/profile/' . $target->getUserIdentifier() . '/roles');

        $this->assertAccessDenied($client);
    }

    /**
     * Counterpart to the test above: editing the roles of a user the admin outranks stays allowed,
     * so the new voter guard does not over-block legitimate role management.
     */
    public function testRolesActionAllowsEditingLowerPrivilegedUser(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_ADMIN);
        $this->grantRolesOtherProfileToAdmin();

        $target = $this->getUserByRole(User::ROLE_USER);
        $targetName = $target->getUserIdentifier();
        self::assertEquals([User::ROLE_USER], $target->getRoles());

        $this->request($client, '/profile/' . $targetName . '/roles');
        self::assertTrue($client->getResponse()->isSuccessful());

        // the admin may assign the teamlead role, but not the super admin role
        $rendered = $client->getResponse()->getContent();
        self::assertIsString($rendered);
        self::assertStringNotContainsString('value="ROLE_SUPER_ADMIN"', $rendered);

        $form = $client->getCrawler()->filter('form[name=user_roles]')->form();
        $client->submit($form, [
            'user_roles[roles]' => [
                'ROLE_TEAMLEAD',
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode($targetName) . '/roles'));
        $client->followRedirect();

        $target = $this->getUserByName($targetName);
        self::assertContains(User::ROLE_TEAMLEAD, $target->getRoles());
    }

    /**
     * Grants ROLE_ADMIN the (non-default) permission to edit other users' roles and busts the cache.
     */
    private function grantRolesOtherProfileToAdmin(): void
    {
        $this->grantPermissionToAdmin('roles_other_profile');
    }

    /**
     * Grants ROLE_ADMIN a (non-default) permission and busts the cache.
     */
    private function grantPermissionToAdmin(string $permissionName): void
    {
        $role = (new Role())->setName(User::ROLE_ADMIN);
        $permission = (new RolePermission())->setRole($role)->setPermission($permissionName)->setAllowed(true);
        $em = $this->getEntityManager();
        $em->persist($role);
        $em->flush();
        /** @var PermissionService $permissionService */
        $permissionService = $this->getPrivateService(PermissionService::class);
        $permissionService->saveRolePermission($permission);
    }

    public function testRolesAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/roles');

        /** @var User $user */
        $user = $this->getUserByRole(User::ROLE_USER);

        self::assertEquals(['ROLE_USER'], $user->getRoles());

        $form = $client->getCrawler()->filter('form[name=user_roles]')->form();
        $client->submit($form, [
            'user_roles[roles]' => [
                0 => 'ROLE_TEAMLEAD',
                2 => 'ROLE_SUPER_ADMIN',
            ]
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/roles'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasFlashSuccess($client);

        $user = $this->getUserByRole(User::ROLE_USER);

        self::assertEquals(['ROLE_TEAMLEAD', 'ROLE_SUPER_ADMIN', 'ROLE_USER'], $user->getRoles());
    }

    public function testTeamsActionIsSecured(): void
    {
        $this->assertUrlIsSecured('/profile/' . UserFixtures::USERNAME_USER . '/teams');
    }

    public function testTeamsActionIsSecuredForRole(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_TEAMLEAD, '/profile/' . UserFixtures::USERNAME_USER . '/teams');
    }

    public function testTeamsAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        /** @var User $user */
        $user = $this->getUserByRole(User::ROLE_USER);

        $fixture = new TeamFixtures();
        $fixture->setAmount(3);
        $fixture->setAddCustomer(true);
        $fixture->setAddUser(false);
        $fixture->addUserToIgnore($user);
        $this->importFixture($fixture);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/teams');

        /** @var User $user */
        $user = $this->getUserByRole(User::ROLE_USER);
        self::assertEquals([], $user->getTeams());

        $form = $client->getCrawler()->filter('form[name=user_teams]')->form();
        /** @var ChoiceFormField $team */
        $team = $form->get('user_teams[teams][0]');
        $team->tick();

        $client->submit($form);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/teams'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasFlashSuccess($client);

        $user = $this->getUserByRole(User::ROLE_USER);

        self::assertCount(1, $user->getTeams());
    }

    public static function getPreferencesTestData(): array
    {
        return [
            // assert that the user doesn't have the "hourly-rate_own_profile" permission
            [User::ROLE_USER, UserFixtures::USERNAME_USER, 82, 82, 'ar', null, false],
            // teamleads are allowed to update their own hourly rate, but not other peoples hourly rate
            [User::ROLE_TEAMLEAD, UserFixtures::USERNAME_TEAMLEAD, 35, 37.5, 'ar', 19.54, true],
            // admins are allowed to update their own hourly rate, but not other peoples hourly rate
            [User::ROLE_ADMIN, UserFixtures::USERNAME_ADMIN, 81, 37.5, 'ar', 19.54, true],
            // super-admins are allowed to update other peoples hourly rate
            [User::ROLE_SUPER_ADMIN, UserFixtures::USERNAME_ADMIN, 81, 37.5, 'en', 19.54, true],
            // super-admins are allowed to update their own hourly rate
            [User::ROLE_SUPER_ADMIN, UserFixtures::USERNAME_SUPER_ADMIN, 46, 37.5, 'ar', 19.54, true],
        ];
    }

    #[DataProvider('getPreferencesTestData')]
    public function testPreferencesAction($role, $username, $hourlyRateOriginal, $hourlyRate, string $expectedLocale, float|null $expectedInternalRate, bool $withRateSettings): void
    {
        $client = $this->getClientForAuthenticatedUser($role);
        $this->request($client, '/profile/' . $username . '/prefs');

        /** @var User $user */
        $user = $this->getUserByName($username);

        self::assertEquals($hourlyRateOriginal, $user->getPreferenceValue(UserPreference::HOURLY_RATE));
        self::assertNull($user->getPreferenceValue(UserPreference::INTERNAL_RATE));
        self::assertEquals('auto', $user->getPreferenceValue(UserPreference::SKIN));

        $data = [
            UserPreference::TIMEZONE => ['value' => 'America/Creston'],
            UserPreference::LANGUAGE => ['value' => 'ar'],
            UserPreference::LOCALE => ['value' => 'ru'],
            UserPreference::FIRST_WEEKDAY => ['value' => 'sunday'],
            UserPreference::SKIN => ['value' => 'dark'],
        ];

        if ($withRateSettings) {
            $data[UserPreference::HOURLY_RATE] = ['value' => 37.5];
            $data[UserPreference::INTERNAL_RATE] = ['value' => 19.54];
        }

        $form = $client->getCrawler()->filter('form[name=user_preferences_form]')->form();
        $client->submit($form, [
            'user_preferences_form' => [
                'preferences' => $data
            ]
        ]);

        $targetUrl = '/' . $expectedLocale . '/profile/' . urlencode($username) . '/prefs';

        $this->assertIsRedirect($client, $targetUrl);
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasFlashSuccess($client);

        $user = $this->getUserByName($username);

        self::assertEquals($hourlyRate, $user->getPreferenceValue(UserPreference::HOURLY_RATE));
        self::assertEquals($expectedInternalRate, $user->getPreferenceValue(UserPreference::INTERNAL_RATE));
        self::assertEquals('America/Creston', $user->getPreferenceValue(UserPreference::TIMEZONE));
        self::assertEquals('America/Creston', $user->getTimezone());
        self::assertEquals('ar', $user->getPreferenceValue(UserPreference::LANGUAGE));
        self::assertEquals('ru', $user->getPreferenceValue(UserPreference::LOCALE));
        self::assertEquals('ru', $user->getLocale());
        self::assertEquals('ar', $user->getLanguage());
        self::assertEquals('dark', $user->getPreferenceValue(UserPreference::SKIN));
        self::assertEquals('sunday', $user->getPreferenceValue(UserPreference::FIRST_WEEKDAY));
        self::assertEquals('sunday', $user->getFirstDayOfWeek());
    }

    public function testIsTwoFactorSecure(): void
    {
        $this->assertUrlIsSecured('/profile/' . UserFixtures::USERNAME_USER . '/2fa');
    }

    public function testTwoFactor(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $user = $this->getUserByName(UserFixtures::USERNAME_USER);
        self::assertFalse($user->hasTotpSecret());

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        self::assertTrue($client->getResponse()->isSuccessful());

        // the secret is only stored in the user after the code was confirmed
        $user = $this->getUserByName(UserFixtures::USERNAME_USER);
        self::assertFalse($user->hasTotpSecret());

        $formUrl = $this->createUrl('/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);

        self::assertStringContainsString(' data-toggle="tooltip" title="Click to show code" alt="TOTP QR Code" style="max-width: 200px; max-height: 200px;" src="', $content);
        self::assertStringContainsString('<form name="user_two_factor" method="post" action="' . $formUrl . '" id="user_two_factor_form">', $content);

        // the pending secret is kept in the session, reloading the page shows the same secret
        $secret = $client->getCrawler()->filter('#totp_secret')->text();
        self::assertNotEmpty($secret);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        self::assertSame($secret, $client->getCrawler()->filter('#totp_secret')->text());
    }

    public function testActivateTwoFactor(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        self::assertTrue($client->getResponse()->isSuccessful());
        $secret = $client->getCrawler()->filter('#totp_secret')->text();
        self::assertNotEmpty($secret);

        $form = $client->getCrawler()->filter('form[name=user_two_factor]')->form();
        $client->submit($form, [
            'user_two_factor' => [
                'code' => TOTP::createFromSecret($secret)->now(),
            ]
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/profile/' . UserFixtures::USERNAME_USER . '/2fa'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $user = $this->getUserByName(UserFixtures::USERNAME_USER);
        self::assertTrue($user->isTotpAuthenticationEnabled());
        self::assertSame($secret, $user->getTotpSecret());

        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);
        self::assertStringNotContainsString($secret, $content);
    }

    public function testTwoFactorAsAdmin(): void
    {
        $this->assertUrlIsSecuredForRole(User::ROLE_ADMIN, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
    }

    /**
     * Must be called before the client is created: activating 2FA resets the security signature and would invalidate the session.
     */
    private function activateTwoFactor(string $username): void
    {
        $user = $this->getUserByName($username);
        $user->setTotpSecret('JBSWY3DPEHPK3PXP');
        $user->enableTotpAuthentication();
        $em = $this->getEntityManager();
        $em->persist($user);
        $em->flush();

        self::ensureKernelShutdown();
    }

    public function testTwoFactorHidesSecretWhenActivated(): void
    {
        $this->activateTwoFactor(UserFixtures::USERNAME_USER);
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);

        self::assertStringNotContainsString('alt="TOTP QR Code"', $content);
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $content);
        self::assertStringNotContainsString('<form name="user_two_factor"', $content);
        self::assertStringContainsString('id="user_two_factor_button"', $content);
    }

    public function testTwoFactorAsSuperAdmin(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);

        // super-admins must never see the secret of other users
        self::assertStringNotContainsString('alt="TOTP QR Code"', $content);
        self::assertStringNotContainsString('<form name="user_two_factor"', $content);
        self::assertStringNotContainsString('id="user_two_factor_button"', $content);
        self::assertFalse($this->getUserByName(UserFixtures::USERNAME_USER)->hasTotpSecret());
    }

    public function testTwoFactorAsSuperAdminForActivatedUser(): void
    {
        $this->activateTwoFactor(UserFixtures::USERNAME_USER);
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);
        $deactivateUrl = $this->createUrl('/profile/' . UserFixtures::USERNAME_USER . '/2fa_deactivate');

        self::assertStringNotContainsString('alt="TOTP QR Code"', $content);
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $content);
        // super-admins can still deactivate 2FA, e.g. if the user lost the device
        self::assertStringContainsString('action="' . $deactivateUrl . '"', $content);
    }

    public function testDeactivateTwoFactorResetsSecret(): void
    {
        $this->activateTwoFactor(UserFixtures::USERNAME_USER);
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);

        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/2fa');
        $form = $client->getCrawler()->filter('#user_two_factor_form')->form();
        $client->submit($form);
        $this->assertIsRedirect($client, $this->createUrl('/profile/' . UserFixtures::USERNAME_USER . '/2fa'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $user = $this->getUserByName(UserFixtures::USERNAME_USER);
        self::assertFalse($user->isTotpAuthenticationEnabled());
        self::assertFalse($user->hasTotpSecret());

        // re-activation must use a new secret, the old one might have been seen by someone else
        $secret = $client->getCrawler()->filter('#totp_secret')->text();
        self::assertNotEmpty($secret);
        self::assertNotEquals('JBSWY3DPEHPK3PXP', $secret);
    }

    public function testActivateTwoFactorWithEmptyToken(): void
    {
        $this->assertFormHasValidationError(
            User::ROLE_USER,
            '/profile/' . UserFixtures::USERNAME_USER . '/2fa',
            'form[name=user_two_factor]',
            [
                'user_two_factor' => [
                    'code' => ''
                ]
            ],
            ['#user_two_factor_code']
        );
    }

    public function testActivateTwoFactorWithWrongToken(): void
    {
        $this->assertFormHasValidationError(
            User::ROLE_USER,
            '/profile/' . UserFixtures::USERNAME_USER . '/2fa',
            'form[name=user_two_factor]',
            [
                'user_two_factor' => [
                    'code' => '1234567890oikjhb'
                ]
            ],
            ['#user_two_factor_code']
        );
    }

    public function testIsTwoFactorDeactivateSecure(): void
    {
        $this->assertUrlIsSecured('/profile/' . UserFixtures::USERNAME_USER . '/2fa_deactivate', 'POST');
    }

    public function testContractActionIsSecured(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/contract');
        self::assertFalse($client->getResponse()->isSuccessful());
    }

    public function testContractActionWithTooManyHours(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $crawler = $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/contract');
        $form = $crawler->filter('form[name=user_contract]')->form();

        $result = $client->submit($form, [
            'user_contract[work_monday]' => '25:00',
        ]);

        self::assertTrue($client->getResponse()->isSuccessful());
        $validationErrors = $result->filter('form[name=user_contract] div.invalid-feedback.d-block');
        self::assertCount(1, $validationErrors);
        self::assertSame('A maximum duration of 24:00 is allowed.', $validationErrors->text(null, true));
    }

    public function testContractAction(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $this->request($client, '/profile/' . UserFixtures::USERNAME_USER . '/contract');
        self::assertTrue($client->getResponse()->isSuccessful());

        $user = $this->getUserByRole(User::ROLE_USER);
        $calculator = (new WorkingTimeModeDay())->getCalculator($user);

        self::assertEquals(0, $calculator->getWorkHoursForDay(new \DateTime('monday this week')));
        self::assertEquals(0, $calculator->getWorkHoursForDay(new \DateTime('tuesday this week')));
        self::assertEquals(0, $calculator->getWorkHoursForDay(new \DateTime('wednesday this week')));
        self::assertEquals(0, $calculator->getWorkHoursForDay(new \DateTime('thursday this week')));
        self::assertEquals(0, $calculator->getWorkHoursForDay(new \DateTime('friday this week')));
        self::assertEquals(0, $calculator->getWorkHoursForDay(new \DateTime('saturday this week')));
        self::assertEquals(0, $calculator->getWorkHoursForDay(new \DateTime('sunday this week')));

        $form = $client->getCrawler()->filter('form[name=user_contract]')->form();

        $client->submit($form, [
            'user_contract[work_monday]' => '1:00',
            'user_contract[work_tuesday]' => '2:00',
            'user_contract[work_wednesday]' => '3:00',
            'user_contract[work_thursday]' => '4:30',
            'user_contract[work_friday]' => '5:12',
            'user_contract[work_saturday]' => '6:59',
            'user_contract[work_sunday]' => '0:01',
        ]);

        $this->assertIsRedirect($client, $this->createUrl('/profile/' . urlencode(UserFixtures::USERNAME_USER) . '/contract'));
        $client->followRedirect();
        self::assertTrue($client->getResponse()->isSuccessful());

        $this->assertHasFlashSuccess($client);

        $user = $this->getUserByRole(User::ROLE_USER);
        $calculator = (new WorkingTimeModeDay())->getCalculator($user);

        self::assertEquals(3600, $calculator->getWorkHoursForDay(new \DateTime('monday this week')));
        self::assertEquals(7200, $calculator->getWorkHoursForDay(new \DateTime('tuesday this week')));
        self::assertEquals(10800, $calculator->getWorkHoursForDay(new \DateTime('wednesday this week')));
        self::assertEquals(16200, $calculator->getWorkHoursForDay(new \DateTime('thursday this week')));
        self::assertEquals(18720, $calculator->getWorkHoursForDay(new \DateTime('friday this week')));
        self::assertEquals(25140, $calculator->getWorkHoursForDay(new \DateTime('saturday this week')));
        self::assertEquals(60, $calculator->getWorkHoursForDay(new \DateTime('sunday this week')));
    }

    /**
     * Changing the team memberships of a user requires a full login.
     */
    public function testTeamsActionRequiresFullAuthentication(): void
    {
        $client = $this->getClientWithRememberedSession(UserFixtures::USERNAME_SUPER_ADMIN);
        $user = $this->getUserByRole(User::ROLE_USER);

        $fixture = new TeamFixtures();
        $fixture->setAmount(1);
        $fixture->setAddUser(false);
        $fixture->addUserToIgnore($user);
        $teams = $this->importFixture($fixture);

        $this->assertPageRequiresFullAuthentication($client, '/profile/' . UserFixtures::USERNAME_USER . '/teams', ['user_teams' => ['teams' => [$teams[0]->getId()]]]);

        $this->getEntityManager()->clear();
        self::assertEquals([], $this->getUserByRole(User::ROLE_USER)->getTeams());
    }
}
