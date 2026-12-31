<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Security;

use App\Configuration\SamlConfiguration;
use App\Configuration\SystemConfiguration;
use App\Controller\Security\SecurityController;
use App\DataFixtures\UserFixtures;
use App\Entity\User;
use App\Tests\Configuration\TestConfigLoader;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * This test makes sure the login and registration work as expected.
 * The logic is located in the FOSUserBundle and already tested, but we use a different layout.
 */
#[Group('integration')]
class SecurityControllerTest extends AbstractControllerBaseTestCase
{
    public function testRootUrlIsRedirectedToLogin(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        $this->assertIsRedirect($client, $this->createUrl('/homepage'));
        $client->followRedirect();
        $this->assertIsRedirect($client, $this->createUrl('/login'));
    }

    public function testLoginPageIsRendered(): void
    {
        $client = self::createClient();
        $this->request($client, '/login');

        $response = $client->getResponse();
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $response->getContent();
        self::assertStringContainsString('<title>Kimai</title>', $content);
        self::assertStringContainsString('<form action="/en/login_check" method="post"', $content);
        self::assertStringContainsString('<input autocomplete="username" type="text" id="username" name="_username"', $content);
        self::assertStringContainsString('<input autocomplete="current-password" id="password" name="_password" type="password"', $content);
        self::assertStringContainsString('">Log in</button>', $content);
        self::assertStringContainsString('<input type="hidden" name="_csrf_token" value="', $content);
        self::assertStringNotContainsString('<a href="/en/register/"', $content);
        self::assertStringNotContainsString('Register a new account', $content);
    }

    public function testLoginPositive(): void
    {
        $client = self::createClient();
        $this->request($client, '/login');

        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('body form')->form();
        $client->submit($form, [
            '_username' => UserFixtures::USERNAME_SUPER_ADMIN,
            '_password' => UserFixtures::DEFAULT_PASSWORD
        ]);

        $this->assertIsRedirect($client); // redirect to root URL
        $client->followRedirect();

        $this->assertIsRedirect($client, '/homepage'); // redirect to homepage
        $client->followRedirect();

        $this->assertIsRedirect($client, '/timesheet/'); // redirect to configured start page
        $client->followRedirect();

        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testLoginAlreadyLoggedIn(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_TEAMLEAD);

        $this->request($client, '/login');

        $this->assertIsRedirect($client, '/homepage'); // redirect to homepage
        $client->followRedirect();

        $this->assertIsRedirect($client, '/timesheet/'); // redirect to configured start page
        $client->followRedirect();

        self::assertTrue($client->getResponse()->isSuccessful());
    }

    public function testLoginNegative(): void
    {
        $client = self::createClient();
        $this->request($client, '/login');

        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('body form')->form();
        $client->submit($form, [
            '_username' => 'susan_super',
            '_password' => '1234567890'
        ]);

        $this->assertIsRedirect($client); // redirect to root URL
        $client->followRedirect();

        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertStringContainsString('<div class="alert alert-important alert-danger">Invalid credentials.</div>', $client->getResponse()->getContent());
    }

    /**
     * A CSRF token stays valid for the lifetime of the session, so it cannot be the only protection.
     */
    public function testLoginCheckIsNotReachableWithDeactivatedLoginForm(): void
    {
        $client = self::createClient();
        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());

        // the token was fetched before the login form was deactivated
        $token = $client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
        self::assertNotEmpty($token);

        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', false);

        $client->request('POST', $this->createUrl('/login_check'), [
            '_username' => UserFixtures::USERNAME_SUPER_ADMIN,
            '_password' => UserFixtures::DEFAULT_PASSWORD,
            '_csrf_token' => $token,
        ]);
        self::assertSame(404, $client->getResponse()->getStatusCode());

        $this->request($client, '/homepage');
        $this->assertIsRedirect($client, $this->createUrl('/login'));
    }

    public function testLoginPositiveWithSamlAndActivatedLoginForm(): void
    {
        $client = self::createClient();
        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', true);

        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('body form')->form();
        $client->submit($form, [
            '_username' => UserFixtures::USERNAME_SUPER_ADMIN,
            '_password' => UserFixtures::DEFAULT_PASSWORD
        ]);

        $this->assertIsRedirect($client); // redirect to root URL
        $client->followRedirect();

        $this->assertIsRedirect($client, '/homepage'); // redirect to homepage
    }

    /**
     * Logs in with the form login and drops the session afterward, so the next request is authenticated by the remember-me cookie.
     */
    private function createRememberedClient(): HttpKernelBrowser
    {
        $client = self::createClient();
        $this->request($client, '/login');
        $form = $client->getCrawler()->filter('body form')->form();
        $client->submit($form, [
            '_username' => UserFixtures::USERNAME_USER,
            '_password' => UserFixtures::DEFAULT_PASSWORD
        ]);
        $this->assertIsRedirect($client);

        $cookieJar = $client->getCookieJar();
        self::assertNotNull($cookieJar->get('KIMAI_REMEMBER'));
        foreach ($cookieJar->all() as $cookie) {
            if ($cookie->getName() !== 'KIMAI_REMEMBER') {
                $cookieJar->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }

        return $client;
    }

    /**
     * Changes the authentication type without User::setAuth(), which would invalidate the password and with it the remember-me cookie.
     */
    private function changeAuthOfUser(string $auth): void
    {
        $user = $this->loadUserFromDatabase(UserFixtures::USERNAME_USER);
        (new \ReflectionProperty(User::class, 'auth'))->setValue($user, $auth);
        $em = $this->getEntityManager();
        $em->persist($user);
        $em->flush();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function getPasswordLoginAuthTypes(): array
    {
        return [
            'internal' => [User::AUTH_INTERNAL],
            'ldap' => [User::AUTH_LDAP],
        ];
    }

    #[DataProvider('getPasswordLoginAuthTypes')]
    public function testUnlockPageIsRenderedForRememberedUser(string $auth): void
    {
        $client = $this->createRememberedClient();
        $this->changeAuthOfUser($auth);

        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Unlock account', $content);
        self::assertStringContainsString('<input type="hidden" name="_username" value="' . UserFixtures::USERNAME_USER . '">', $content);
        self::assertStringContainsString('name="_password" type="password"', $content);
        self::assertStringContainsString('<a class="btn w-100 mt-2" href="/en/logout">', $content);
        self::assertStringNotContainsString('id="social-login-button"', $content);
    }

    /**
     * With SAML and the login form, the unlock page offers both: unlocking with the password and the SAML login.
     */
    public function testUnlockPageIsRenderedForRememberedUserWithSaml(): void
    {
        $client = $this->createRememberedClient();

        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', true);

        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Unlock account', $content);
        self::assertStringContainsString('<input type="hidden" name="_username" value="' . UserFixtures::USERNAME_USER . '">', $content);
        self::assertStringContainsString('name="_password" type="password"', $content);
        self::assertStringContainsString('<a href="/auth/saml/login" id="social-login-button"', $content);
    }

    /**
     * SAML users cannot unlock the session with a password: the regular login page has to be shown.
     */
    public function testLoginPageIsRenderedForRememberedSamlUser(): void
    {
        $client = $this->createRememberedClient();

        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', true);
        $this->changeAuthOfUser(User::AUTH_SAML);

        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('Unlock account', $content);
        self::assertStringNotContainsString('<input type="hidden" name="_username"', $content);
        self::assertStringContainsString('<input autocomplete="username" type="text" id="username" name="_username"', $content);
        self::assertStringContainsString('<a href="/auth/saml/login" id="social-login-button"', $content);
    }

    /**
     * Without the login form, a remembered user cannot unlock the session with the password: the regular
     * login page has to be shown, which offers the SAML login.
     */
    public function testLoginPageIsRenderedForRememberedUserWithDeactivatedLoginForm(): void
    {
        $client = $this->createRememberedClient();

        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', false);

        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('<a href="/auth/saml/login" id="social-login-button"', $content);
        self::assertStringNotContainsString('name="_password"', $content);
        self::assertStringNotContainsString('name="_username"', $content);
        self::assertStringNotContainsString('Unlock account', $content);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function getExternalAuthTypes(): array
    {
        return [
            'saml' => [User::AUTH_SAML],
            'ldap' => [User::AUTH_LDAP],
        ];
    }

    /**
     * Accounts which were switched to SAML or LDAP by older versions still own their internal password hash:
     * they must not be able to log in with the form login (LDAP is deactivated, so no bind() is executed).
     */
    #[DataProvider('getExternalAuthTypes')]
    public function testLoginNegativeForExternalUserWithOldPassword(string $auth): void
    {
        $client = self::createClient();
        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', true);

        $user = $this->loadUserFromDatabase(UserFixtures::USERNAME_USER);
        // simulates the migration of an old version: User::setAuth() would invalidate the password
        (new \ReflectionProperty(User::class, 'auth'))->setValue($user, $auth);
        $em = $this->getEntityManager();
        $em->persist($user);
        $em->flush();

        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('body form')->form();
        $client->submit($form, [
            '_username' => UserFixtures::USERNAME_USER,
            '_password' => UserFixtures::DEFAULT_PASSWORD
        ]);

        $this->assertIsRedirect($client); // redirect to root URL
        $client->followRedirect();

        self::assertTrue($client->getResponse()->isSuccessful());
        self::assertStringContainsString('<div class="alert alert-important alert-danger">Invalid credentials.</div>', (string) $client->getResponse()->getContent());
    }

    /**
     * LDAP users authenticate with the login form, so it cannot be deactivated.
     */
    public function testLoginCheckIsReachableWithLdap(): void
    {
        if (!class_exists('Laminas\Ldap\Ldap')) {
            $this->markTestSkipped('Laminas LDAP is not installed');
        }

        $client = self::createClient();
        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', false);
        $this->setSystemConfiguration('ldap.activate', true);

        // the missing CSRF token rejects the login, before a connection to the LDAP server would be opened
        $client->request('POST', $this->createUrl('/login_check'), [
            '_username' => UserFixtures::USERNAME_SUPER_ADMIN,
            '_password' => UserFixtures::DEFAULT_PASSWORD,
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/login'));
    }

    public function testCheckAction(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('You must configure the check path to be handled by the firewall using form_login in your security firewall configuration.');

        self::createClient(); // just to bootstrap the container
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $systemConfig = new SystemConfiguration(new TestConfigLoader([]), ['saml' => ['activate' => true]]);
        $samlConfig = new SamlConfiguration($systemConfig);
        $sut = new SecurityController($csrf, $samlConfig, $systemConfig);
        $sut->checkAction();
    }

    public function testLogoutAction(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('You must activate the logout in your security firewall configuration.');

        self::createClient(); // just to bootstrap the container
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $systemConfig = new SystemConfiguration(new TestConfigLoader([]), ['saml' => ['activate' => true]]);
        $samlConfig = new SamlConfiguration($systemConfig);
        $sut = new SecurityController($csrf, $samlConfig, $systemConfig);
        $sut->logoutAction();
    }
}
