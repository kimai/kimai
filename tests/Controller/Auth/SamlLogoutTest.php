<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Auth;

use App\DataFixtures\UserFixtures;
use App\Entity\User;
use App\Saml\SamlToken;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

/**
 * Makes sure that the "Single Logout Service" works together with the firewall:
 * a logout request of the identity provider terminates the session of a SAML user and never redirects to a foreign URL.
 */
#[Group('integration')]
class SamlLogoutTest extends AbstractControllerBaseTestCase
{
    private const IDP_ENTITY_ID = 'https://idp.example.com/metadata';
    private const IDP_LOGOUT_URL = 'https://idp.example.com/slo';
    private const ATTACKER_URL = 'https://attacker.example.org/phishing';
    private const URL_LOGOUT = '/auth/saml/logout';
    private const URL_PROTECTED = '/profile/' . UserFixtures::USERNAME_USER;

    protected function tearDown(): void
    {
        // php-saml reads the SAML messages from the superglobals
        unset($_GET['SAMLRequest'], $_GET['SAMLResponse'], $_GET['RelayState'], $_REQUEST['RelayState']);

        parent::tearDown();
    }

    private function activateSaml(?string $idpLogoutUrl): void
    {
        $this->setSystemConfiguration('saml.activate', true);
        $this->setSystemConfiguration('saml.connection.strict', true);
        $this->setSystemConfiguration('saml.connection.idp.entityId', self::IDP_ENTITY_ID);
        $this->setSystemConfiguration('saml.connection.idp.singleSignOnService.url', 'https://idp.example.com/sso');
        $this->setSystemConfiguration('saml.connection.idp.singleLogoutService.url', $idpLogoutUrl);
        // php-saml refuses a configuration without certificate, it is not used for the unsigned messages of these tests
        $this->setSystemConfiguration('saml.connection.idp.x509cert', 'MIICertificateOfTheIdentityProvider');
        $this->setSystemConfiguration('saml.connection.sp.entityId', 'https://kimai.example.com/auth/saml/metadata');
        $this->setSystemConfiguration('saml.connection.sp.assertionConsumerService.url', 'https://kimai.example.com/auth/saml/acs');
        $this->setSystemConfiguration('saml.connection.sp.singleLogoutService.url', 'https://kimai.example.com/auth/saml/logout');
        $this->setSystemConfiguration('saml.connection.security.wantMessagesSigned', false);
    }

    /**
     * SAML users get the same session as after a login via the identity provider.
     */
    private function getClientForUser(string $auth): HttpKernelBrowser
    {
        $client = self::createClient();

        // without User::setAuth(), which would invalidate the password
        $user = $this->loadUserFromDatabase(UserFixtures::USERNAME_USER);
        (new \ReflectionProperty(User::class, 'auth'))->setValue($user, $auth);
        $em = $this->getEntityManager();
        $em->persist($user);
        $em->flush();

        if ($auth !== User::AUTH_SAML) {
            $client->loginUser($user, 'secured_area');

            return $client;
        }

        $token = new SamlToken($user, 'secured_area', $user->getRoles());
        $token->setAttribute('nameId', 'john_user@example.com');

        $sessionFactory = self::getContainer()->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $sessionFactory);
        $session = $sessionFactory->createSession();
        $session->set('_security_secured_area', serialize($token));
        $session->save();
        $client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));

        return $client;
    }

    /**
     * @return array<string, string>
     */
    private function createLogoutRequest(string $issuer = self::IDP_ENTITY_ID): array
    {
        $xml = '<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '">'
            . '<saml:Issuer>' . $issuer . '</saml:Issuer>'
            . '<saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">john_user@example.com</saml:NameID>'
            . '</samlp:LogoutRequest>';

        $message = gzdeflate($xml);
        self::assertIsString($message);

        return ['SAMLRequest' => base64_encode($message), 'RelayState' => self::ATTACKER_URL];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function requestLogout(HttpKernelBrowser $client, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $_GET[$name] = $value;
        }
        if (\array_key_exists('RelayState', $parameters)) {
            $_REQUEST['RelayState'] = $parameters['RelayState'];
        }

        $client->request('GET', self::URL_LOGOUT, $parameters);

        unset($_GET['SAMLRequest'], $_GET['SAMLResponse'], $_GET['RelayState'], $_REQUEST['RelayState']);
    }

    private function assertRedirectToIdentityProvider(HttpKernelBrowser $client): void
    {
        $response = $client->getResponse();
        self::assertTrue($response->isRedirect());

        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith(self::IDP_LOGOUT_URL . '?SAMLResponse=', $location);
        self::assertStringNotContainsString('attacker.example.org', (string) parse_url($location, PHP_URL_HOST));
    }

    private function assertIsLoggedIn(HttpKernelBrowser $client): void
    {
        $this->request($client, self::URL_PROTECTED);
        self::assertTrue($client->getResponse()->isSuccessful());
    }

    private function assertIsLoggedOut(HttpKernelBrowser $client): void
    {
        $this->request($client, self::URL_PROTECTED);
        $this->assertIsRedirect($client, $this->createUrl('/login'));
    }

    public function testLogoutRequestTerminatesSessionOfSamlUser(): void
    {
        $client = $this->getClientForUser(User::AUTH_SAML);
        $this->activateSaml(self::IDP_LOGOUT_URL);
        $this->assertIsLoggedIn($client);

        $this->requestLogout($client, $this->createLogoutRequest());

        $this->assertRedirectToIdentityProvider($client);
        $this->assertIsLoggedOut($client);
    }

    /**
     * The identity provider only knows the sessions that were started via SAML.
     */
    public function testLogoutRequestKeepsSessionOfInternalUser(): void
    {
        $client = $this->getClientForUser(User::AUTH_INTERNAL);
        $this->activateSaml(self::IDP_LOGOUT_URL);

        $this->requestLogout($client, $this->createLogoutRequest());

        $this->assertRedirectToIdentityProvider($client);
        $this->assertIsLoggedIn($client);
    }

    public function testLogoutRequestWithoutSessionIsAnswered(): void
    {
        $client = self::createClient();
        $this->activateSaml(self::IDP_LOGOUT_URL);

        $this->requestLogout($client, $this->createLogoutRequest());

        $this->assertRedirectToIdentityProvider($client);
    }

    /**
     * Without a logout URL of the identity provider, php-saml would redirect to the RelayState.
     */
    public function testLogoutRequestIsRejectedWithoutLogoutUrlOfIdentityProvider(): void
    {
        $client = $this->getClientForUser(User::AUTH_SAML);
        $this->activateSaml(null);

        $this->requestLogout($client, $this->createLogoutRequest());

        self::assertSame(400, $client->getResponse()->getStatusCode());
        self::assertFalse($client->getResponse()->headers->has('Location'));
        $this->assertIsLoggedIn($client);
    }

    public function testLogoutRequestOfUnknownIssuerIsRejected(): void
    {
        $client = $this->getClientForUser(User::AUTH_SAML);
        $this->activateSaml(self::IDP_LOGOUT_URL);

        $this->requestLogout($client, $this->createLogoutRequest('https://attacker.example.org/metadata'));

        self::assertSame(400, $client->getResponse()->getStatusCode());
        self::assertFalse($client->getResponse()->headers->has('Location'));
        $this->assertIsLoggedIn($client);
    }

    public function testInvalidLogoutMessagesNeverRedirectToRelayState(): void
    {
        $client = $this->getClientForUser(User::AUTH_SAML);
        $this->activateSaml(self::IDP_LOGOUT_URL);

        $this->requestLogout($client, ['SAMLRequest' => 'x', 'RelayState' => self::ATTACKER_URL]);
        self::assertSame(400, $client->getResponse()->getStatusCode());

        // a logout response never changes the session: it was terminated before Kimai sent the logout request
        $this->requestLogout($client, ['SAMLResponse' => 'x', 'RelayState' => self::ATTACKER_URL]);
        $this->assertIsRedirect($client, $this->createUrl('/homepage'));

        $this->assertIsLoggedIn($client);
    }

    public function testLogoutWithoutSamlMessageUsesRegularLogout(): void
    {
        $client = $this->getClientForUser(User::AUTH_SAML);
        $this->activateSaml(self::IDP_LOGOUT_URL);

        $client->request('GET', self::URL_LOGOUT);

        $this->assertIsRedirect($client, $this->createUrl('/logout'));
    }

    /**
     * The regular logout URL was used as "Single Logout Service" before the SAML logout endpoint worked.
     */
    public function testRegularLogoutNeverRedirectsToRelayState(): void
    {
        $client = $this->getClientForUser(User::AUTH_SAML);
        $this->activateSaml(null);

        $parameters = $this->createLogoutRequest();
        $_GET = array_merge($_GET, $parameters);
        $_REQUEST['RelayState'] = self::ATTACKER_URL;

        $client->request('GET', $this->createUrl('/logout'), $parameters);

        unset($_GET['SAMLRequest'], $_GET['RelayState'], $_REQUEST['RelayState']);

        $response = $client->getResponse();
        self::assertTrue($response->isRedirect());
        self::assertStringNotContainsString('attacker.example.org', (string) $response->headers->get('Location'));
        $this->assertIsLoggedOut($client);
    }

    public function testRegularLogoutSendsLogoutRequestToIdentityProvider(): void
    {
        $client = $this->getClientForUser(User::AUTH_SAML);
        $this->activateSaml(self::IDP_LOGOUT_URL);

        $client->request('GET', $this->createUrl('/logout'));

        $response = $client->getResponse();
        self::assertTrue($response->isRedirect());
        self::assertStringStartsWith(self::IDP_LOGOUT_URL . '?SAMLRequest=', (string) $response->headers->get('Location'));
        $this->assertIsLoggedOut($client);
    }
}
