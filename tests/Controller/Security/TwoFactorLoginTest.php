<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Security;

use App\DataFixtures\UserFixtures;
use App\Entity\User;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\HttpKernelBrowser;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

/**
 * Makes sure the two-factor authentication form is usable, even if the
 * login form was deactivated (SAML only setup without local password login).
 */
#[Group('integration')]
class TwoFactorLoginTest extends AbstractControllerBaseTestCase
{
    private const URL_2FA = '/auth/2fa';
    private const URL_ADMIN_ONLY = '/admin/user/';
    private const REMEMBER_ME_COOKIE = 'KIMAI_REMEMBER';

    /**
     * A new secret for every test: the used TOTP codes are remembered (replay protection),
     * so tests must not share the same codes.
     *
     * @var non-empty-string|null
     */
    private ?string $totpSecret = null;

    private function activateTwoFactor(string $username): void
    {
        $em = $this->getEntityManager();
        $user = $this->getUserByName($username);
        $this->totpSecret = TOTP::generate(new NativeClock())->getSecret();
        $user->setTotpSecret($this->totpSecret);
        $user->enableTotpAuthentication();
        $em->persist($user);
        $em->flush();
    }

    /**
     * Logs in with username and password, which is only the first step:
     * the user is not authenticated before the TOTP code was validated.
     */
    private function startTwoFactorLogin(HttpKernelBrowser $client, string $username = UserFixtures::USERNAME_USER): void
    {
        $this->submitLoginForm($client, $username);

        $this->assertIsRedirect($client); // redirect to root URL
        $client->followRedirect();

        $this->assertIsRedirect($client, $this->createUrl(self::URL_2FA));
    }

    /**
     * Submits the login (or unlock) form with the given credentials, the CSRF token is taken from the form.
     */
    private function submitLoginForm(HttpKernelBrowser $client, string $username, string $password = UserFixtures::DEFAULT_PASSWORD): void
    {
        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('body form')->form();
        // the unlock form uses a hidden field, which can be replaced by an attacker
        $form->disableValidation();
        $client->submit($form, [
            '_username' => $username,
            '_password' => $password,
        ]);
    }

    private function createTotpCode(): string
    {
        self::assertNotNull($this->totpSecret, 'Two-factor authentication was not activated');

        return TOTP::createFromSecret($this->totpSecret, new NativeClock())->now();
    }

    private function completeTwoFactorLogin(HttpKernelBrowser $client, ?string $code = null): void
    {
        $this->request($client, self::URL_2FA);
        self::assertTrue($client->getResponse()->isSuccessful());

        $form = $client->getCrawler()->filter('body form')->form();
        $client->submit($form, [
            '_auth_code' => $code ?? $this->createTotpCode(),
        ]);

        $this->assertIsRedirect($client);
    }

    /**
     * Simulates a browser whose session expired, but which still has the remember-me cookie.
     */
    private function expireSession(HttpKernelBrowser $client): void
    {
        self::assertNotNull($client->getCookieJar()->get(self::REMEMBER_ME_COOKIE), 'Missing remember-me cookie');
        // the session cookie is named differently in the test environment (mock session storage)
        foreach ($client->getCookieJar()->all() as $cookie) {
            if ($cookie->getName() !== self::REMEMBER_ME_COOKIE) {
                $client->getCookieJar()->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }

    private function assertUnlockFormIsShown(HttpKernelBrowser $client, string $username): void
    {
        $this->request($client, '/login');
        self::assertTrue($client->getResponse()->isSuccessful());
        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);
        self::assertStringContainsString('<input type="hidden" name="_username" value="' . $username . '">', $content);
    }

    private function assertIsFullyAuthenticated(HttpKernelBrowser $client): void
    {
        $this->request($client, '/homepage');
        $this->assertIsRedirect($client);
        self::assertStringNotContainsString(self::URL_2FA, (string) $client->getResponse()->headers->get('Location'));
        self::assertStringNotContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    /**
     * The super-admin is the victim in the attack scenarios: if the attack succeeds the client
     * would gain access to the admin-only pages.
     */
    private function assertHasNoAdminAccess(HttpKernelBrowser $client): void
    {
        $this->request($client, self::URL_ADMIN_ONLY);
        self::assertNotEquals(200, $client->getResponse()->getStatusCode(), 'Attacker gained access to the victims account');
    }

    /**
     * Creates a login link, like the one which is sent in the password reset email.
     *
     * @return array{user: string, expires: int, hash: string}
     */
    private function createLoginLinkParameters(string $username): array
    {
        // the login link handler is firewall-aware and needs an active request on the stack
        $request = Request::create('http://localhost/');
        $stack = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($request);

        try {
            $handler = self::getContainer()->get(LoginLinkHandlerInterface::class);
            self::assertInstanceOf(LoginLinkHandlerInterface::class, $handler);
            $link = $handler->createLoginLink($this->getUserByName($username), $request);
        } finally {
            $stack->pop();
        }

        parse_str((string) parse_url($link->getUrl(), PHP_URL_QUERY), $query);
        self::assertIsString($query['user'] ?? null);
        self::assertIsString($query['expires'] ?? null);
        self::assertIsString($query['hash'] ?? null);

        return ['user' => $query['user'], 'expires' => (int) $query['expires'], 'hash' => $query['hash']];
    }

    public function testTwoFactorFormIsRenderedWithActiveLoginForm(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_USER);
        $this->startTwoFactorLogin($client);

        $this->request($client, self::URL_2FA);
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);
        self::assertStringContainsString('<input id="_auth_code" type="text" name="_auth_code"', $content);
    }

    /**
     * @see https://github.com/kimai/kimai/pull/6136
     */
    public function testTwoFactorFormIsRenderedWithDeactivatedLoginForm(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_USER);
        $this->startTwoFactorLogin($client);

        // company uses SAML and forbids local password logins: the login form is hidden ...
        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('user.login', false);

        $this->request($client, self::URL_2FA);
        self::assertTrue($client->getResponse()->isSuccessful());

        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);

        // ... but the 2FA code form has to stay visible, otherwise the user cannot finish the login
        self::assertStringContainsString('<input id="_auth_code" type="text" name="_auth_code"', $content);
        self::assertStringContainsString('/auth/2fa_check', $content);

        // the deactivated login form is still hidden
        self::assertStringNotContainsString('name="_password"', $content);
        self::assertStringNotContainsString('/login_check', $content);
    }

    /**
     * A user who passed the 2FA and is remembered via cookie does not need to enter the TOTP code again,
     * when re-entering the password on the "unlock" form (e.g. after the session expired).
     */
    public function testRememberedUserCanUnlockWithoutTwoFactor(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_USER);
        $this->startTwoFactorLogin($client);
        $this->completeTwoFactorLogin($client);
        $this->assertIsFullyAuthenticated($client);

        $this->expireSession($client);
        $this->assertUnlockFormIsShown($client, UserFixtures::USERNAME_USER);

        $this->submitLoginForm($client, UserFixtures::USERNAME_USER);
        $this->assertIsRedirect($client);
        $client->followRedirect();

        // no 2FA form, the user is logged in
        $this->assertIsFullyAuthenticated($client);
    }

    /**
     * A TOTP code can be used only once (replay protection), even though it is valid for a longer time.
     */
    public function testTotpCodeCannotBeReused(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_USER);

        $code = $this->createTotpCode();

        $this->startTwoFactorLogin($client);
        $this->completeTwoFactorLogin($client, $code);
        $this->assertIsFullyAuthenticated($client);

        // logout (and forget the remember-me cookie), so the 2FA is required again
        $this->request($client, '/logout');
        $client->getCookieJar()->clear();

        // the attacker knows the password and saw the code
        $this->startTwoFactorLogin($client);
        $this->completeTwoFactorLogin($client, $code);
        $this->assertIsRedirect($client, $this->createUrl(self::URL_2FA));

        $this->request($client, '/homepage');
        $this->assertIsRedirect($client, $this->createUrl(self::URL_2FA));
    }

    /**
     * A remembered user must be able to log in with another account (e.g. shared computer), the
     * remembered state of the previous user is simply replaced.
     */
    public function testRememberedUserCanLoginAsOtherUser(): void
    {
        $client = self::createClient();

        $this->submitLoginForm($client, UserFixtures::USERNAME_USER);
        $this->assertIsRedirect($client);
        $client->followRedirect();
        $this->assertIsFullyAuthenticated($client);

        $this->expireSession($client);
        $this->assertUnlockFormIsShown($client, UserFixtures::USERNAME_USER);

        $this->submitLoginForm($client, UserFixtures::USERNAME_SUPER_ADMIN);
        $this->assertIsRedirect($client);
        $client->followRedirect();
        $this->assertIsFullyAuthenticated($client);

        // the admin-only page requires full authentication and admin permissions
        $this->request($client, self::URL_ADMIN_ONLY);
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    /**
     * Regression test: the remember-me cookie of one account must not skip the 2FA of another account.
     *
     * Attack: login as attacker, delete the session cookie (keep the remember-me cookie), open the "unlock" form
     * and replace the hidden username with the victims username, whose password is known to the attacker.
     */
    public function testRememberedUserCannotSkipTwoFactorOfOtherUser(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_SUPER_ADMIN);

        // attacker logs in with his own account (no 2FA) and receives a remember-me cookie
        $this->submitLoginForm($client, UserFixtures::USERNAME_USER);
        $this->assertIsRedirect($client);
        $client->followRedirect();
        $this->assertIsFullyAuthenticated($client);

        $this->expireSession($client);
        $this->assertUnlockFormIsShown($client, UserFixtures::USERNAME_USER);

        // now try to login as the victim, using the "unlock" form of the attacker:
        // the password is correct, so the login succeeds, but the 2FA of the victim must be enforced
        $this->submitLoginForm($client, UserFixtures::USERNAME_SUPER_ADMIN);
        $this->assertIsRedirect($client); // redirect to root URL
        $client->followRedirect();
        $this->assertIsRedirect($client, $this->createUrl(self::URL_2FA));

        $this->assertHasNoAdminAccess($client);
    }

    /**
     * A fully authenticated session of one account must not be usable to log in another account.
     *
     * The login form is not shown to authenticated users, so the attacker fetches the CSRF token before the login
     * and posts the victims credentials afterward. This is already prevented, because Symfony clears the CSRF
     * tokens on login (see SessionAuthenticationStrategy) - this test makes sure it stays that way.
     */
    public function testAuthenticatedUserCannotReuseCsrfTokenToLoginAsOtherUser(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_SUPER_ADMIN);

        $this->request($client, '/login');
        $form = $client->getCrawler()->filter('body form')->form();
        $csrfField = $form->get('_csrf_token');
        self::assertInstanceOf(FormField::class, $csrfField);
        $csrfToken = $csrfField->getValue();
        self::assertIsString($csrfToken);
        self::assertNotEmpty($csrfToken);

        // attacker logs in with his own account (no 2FA)
        $client->submit($form, [
            '_username' => UserFixtures::USERNAME_USER,
            '_password' => UserFixtures::DEFAULT_PASSWORD,
        ]);
        $this->assertIsRedirect($client);
        $client->followRedirect();
        $this->assertIsFullyAuthenticated($client);

        // now post the victims credentials, while still being logged in as attacker
        $this->request($client, '/login_check', 'POST', [
            '_username' => UserFixtures::USERNAME_SUPER_ADMIN,
            '_password' => UserFixtures::DEFAULT_PASSWORD,
            '_csrf_token' => $csrfToken,
        ]);
        $this->assertIsRedirect($client, $this->createUrl('/login'));

        $this->assertHasNoAdminAccess($client);
    }

    /**
     * A login link (e.g. from the password reset email) must not be usable as remember-me cookie.
     *
     * Both are signed by Symfony's SignatureHasher. With the same secret and signature properties, the hash of a
     * login link is a valid remember-me cookie value. A remember-me login does not trigger the 2FA, which would allow
     * skipping the TOTP code and the "max_uses" limit of the login link.
     */
    public function testLoginLinkCannotBeUsedAsRememberMeCookie(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_SUPER_ADMIN);

        // the attacker has access to the victims mailbox and triggers a password reset
        $link = $this->createLoginLinkParameters(UserFixtures::USERNAME_SUPER_ADMIN);

        // instead of opening the link (which requires the TOTP code), the attacker forges a remember-me cookie from it
        $details = new RememberMeDetails(User::class, $link['user'], $link['expires'], $link['hash']);
        $client->getCookieJar()->set(new Cookie(self::REMEMBER_ME_COOKIE, $details->toString()));

        $this->request($client, '/homepage');
        $this->assertIsRedirect($client, '/login');

        $this->assertHasNoAdminAccess($client);
    }

    /**
     * A remember-me cookie must not be usable as login link.
     *
     * Both are signed by Symfony's SignatureHasher. With the same secret and signature properties, the hash of a
     * remember-me cookie is a valid login link. This would turn a stolen remember-me cookie into a fully authenticated
     * session (without password and TOTP code), which allows changing the password and deactivating the 2FA.
     */
    public function testRememberMeCookieCannotBeUsedAsLoginLink(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_SUPER_ADMIN);

        // the victim logs in and receives a remember-me cookie, which is stolen by the attacker
        $this->startTwoFactorLogin($client, UserFixtures::USERNAME_SUPER_ADMIN);
        $this->completeTwoFactorLogin($client);
        $this->assertIsFullyAuthenticated($client);
        $this->expireSession($client);

        // the attacker is only remembered, which does not grant access to pages requiring a full authentication
        $this->assertHasNoAdminAccess($client);

        $cookie = $client->getCookieJar()->get(self::REMEMBER_ME_COOKIE);
        self::assertNotNull($cookie, 'Missing remember-me cookie');
        $details = RememberMeDetails::fromRawCookie($cookie->getValue());

        // now try to upgrade the remembered session, by using the cookie hash as login link
        $this->request($client, '/auth/link/check?' . http_build_query([
            'user' => $details->getUserIdentifier(),
            'expires' => $details->getExpires(),
            'hash' => $details->getValue(),
        ]));
        $this->assertIsRedirect($client, '/login');

        $this->assertHasNoAdminAccess($client);
    }

    /**
     * A login link opened in a remembered session must not skip the 2FA.
     */
    public function testRememberedUserCannotSkipTwoFactorWithLoginLink(): void
    {
        $client = self::createClient();
        $this->activateTwoFactor(UserFixtures::USERNAME_SUPER_ADMIN);

        // the victim logs in and receives a remember-me cookie, which is stolen by the attacker
        $this->startTwoFactorLogin($client, UserFixtures::USERNAME_SUPER_ADMIN);
        $this->completeTwoFactorLogin($client);
        $this->assertIsFullyAuthenticated($client);
        $this->expireSession($client);

        // the attacker is only remembered, which does not grant access to pages requiring a full authentication
        $this->assertHasNoAdminAccess($client);

        $link = $this->createLoginLinkParameters(UserFixtures::USERNAME_SUPER_ADMIN);
        $this->request($client, '/auth/link/check?' . http_build_query($link));
        $this->assertIsRedirect($client);

        // the login link was valid, but the TOTP code is still required
        $this->request($client, '/homepage');
        $this->assertIsRedirect($client, $this->createUrl(self::URL_2FA));

        $this->assertHasNoAdminAccess($client);
    }

    /**
     * Changing security relevant data (like the email) must terminate the sessions on all other devices.
     */
    public function testSecuritySignatureResetTerminatesOtherSessions(): void
    {
        $client = self::createClient();

        $this->submitLoginForm($client, UserFixtures::USERNAME_USER);
        $this->assertIsRedirect($client);
        $client->followRedirect();
        $this->assertIsFullyAuthenticated($client);

        // the email is changed on another device
        $em = $this->getEntityManager();
        $user = $this->getUserByName(UserFixtures::USERNAME_USER);
        $user->setEmail('changed@example.com');
        $em->persist($user);
        $em->flush();
        self::assertNotEquals('', $user->getSignatureDate());

        // session and remember-me cookie are both invalid
        $this->request($client, '/homepage');
        $this->assertIsRedirect($client, '/login');
    }

    /**
     * Requiring a password reset must terminate all sessions and remember-me cookies of the user,
     * e.g. a stolen session must not be able to set a new password through the password wizard.
     */
    public function testRequirePasswordResetTerminatesOtherSessions(): void
    {
        $client = self::createClient();

        $this->submitLoginForm($client, UserFixtures::USERNAME_USER);
        $this->assertIsRedirect($client);
        $client->followRedirect();
        $this->assertIsFullyAuthenticated($client);

        // an administrator requires a password reset
        $em = $this->getEntityManager();
        $user = $this->getUserByName(UserFixtures::USERNAME_USER);
        $user->setRequiresPasswordReset(true);
        $em->persist($user);
        $em->flush();
        self::assertNotEquals('', $user->getSignatureDate());

        // session and remember-me cookie are both invalid
        $this->request($client, '/homepage');
        $this->assertIsRedirect($client, '/login');

        // after the next login the password must be changed
        $this->submitLoginForm($client, UserFixtures::USERNAME_USER);
        $this->assertIsRedirect($client);
        $client->followRedirect();
        $this->assertIsRedirect($client, '/wizard/password');
    }

    /**
     * A password reset link of a user with 2FA: the TOTP code is required before the password can be changed.
     */
    public function testPasswordResetWithTwoFactor(): void
    {
        // the password reset requires trusted hosts, as the login link is generated from the request host
        $_ENV['TRUSTED_HOSTS'] = 'localhost';
        $_SERVER['TRUSTED_HOSTS'] = 'localhost';

        try {
            $client = self::createClient();
            $this->activateTwoFactor(UserFixtures::USERNAME_USER);

            $this->request($client, '/resetting/request');
            self::assertTrue($client->getResponse()->isSuccessful());
            $client->submit($client->getCrawler()->filter('form')->form(), [
                'username' => UserFixtures::USERNAME_USER,
            ]);
            $this->assertIsRedirect($client, '/resetting/check-email');

            self::assertEmailCount(1);
            $email = self::getMailerMessage();
            self::assertInstanceOf(Email::class, $email);
            preg_match('#href="([^"]+/auth/link/check\?[^"]+)"#', (string) $email->getHtmlBody(), $matches);
            self::assertArrayHasKey(1, $matches, 'Missing login link in email');

            $this->requestPure($client, html_entity_decode($matches[1]));
            $this->assertIsRedirect($client);
            $client->followRedirect();
            $this->assertIsRedirect($client, $this->createUrl(self::URL_2FA));

            // the password wizard is not reachable before the TOTP code was entered
            $this->request($client, '/wizard/password');
            $this->assertIsRedirect($client, $this->createUrl(self::URL_2FA));

            // redirects to the previously requested password wizard
            $this->completeTwoFactorLogin($client);
            $this->assertIsRedirect($client, '/wizard/password');
            $this->assertAccessIsGranted($client, '/wizard/password');

            // any other page redirects to the password wizard
            $this->request($client, '/timesheet/');
            $this->assertIsRedirect($client, '/wizard/password');

            $this->getEntityManager()->clear();
            self::assertTrue($this->getUserByName(UserFixtures::USERNAME_USER)->requiresPasswordReset());
        } finally {
            unset($_ENV['TRUSTED_HOSTS'], $_SERVER['TRUSTED_HOSTS']);
            // the kernel sets the trusted hosts process wide, reset them so they do not leak into other tests
            Request::setTrustedHosts([]);
        }
    }
}
