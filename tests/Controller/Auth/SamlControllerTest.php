<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Auth;

use App\Configuration\SamlConfiguration;
use App\Configuration\SamlConfigurationInterface;
use App\Configuration\SystemConfiguration;
use App\Controller\Auth\SamlController;
use App\Entity\User;
use App\Saml\SamlAuthFactory;
use App\Saml\SamlLogoutSubscriber;
use App\Saml\SamlRequestStorage;
use App\Tests\Configuration\TestConfigLoader;
use App\Tests\Mocks\Saml\SamlAuthFactoryFactory;
use App\Tests\Mocks\SecurityFactory;
use App\Tests\Mocks\SystemConfigurationFactory;
use OneLogin\Saml2\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

#[Group('integration')]
class SamlControllerTest extends TestCase
{
    protected function getSystemConfigurationMock(array $settings, array $loaderSettings = []): SystemConfiguration
    {
        $loader = new TestConfigLoader($loaderSettings);

        return SystemConfigurationFactory::create($loader, $settings);
    }

    protected function getDefaultSettings(bool $activated = true): array
    {
        return [
            'saml' => [
                'activate' => $activated,
            ]
        ];
    }

    protected function getAuth(): Auth
    {
        return (new SamlAuthFactoryFactory($this))->create()->create();
    }

    protected function getSamlConfiguration(bool $activated = true): SamlConfiguration
    {
        return new SamlConfiguration($this->getSystemConfigurationMock($this->getDefaultSettings($activated), []));
    }

    public function testAssertionConsumerServiceAction(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('You must configure the check path in your firewall.');

        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();

        $sut = $this->getSut($factory, $this->getSamlConfiguration());
        $sut->assertionConsumerServiceAction();
    }

    public function getSut(SamlAuthFactory $authFactory, SamlConfigurationInterface $samlConfiguration, ?Security $security = null, ?LoggerInterface $logger = null): SamlController
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/route/' . $name);

        $container = new Container();
        $container->set('router', $router);

        $sut = new SamlController(
            $authFactory,
            $samlConfiguration,
            $security ?? (new SecurityFactory($this))->create(),
            new SamlRequestStorage(),
            $logger ?? $this->createMock(LoggerInterface::class)
        );
        $sut->setContainer($container);

        return $sut;
    }

    private function getAuthFactory(Auth $auth): SamlAuthFactory
    {
        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();
        $factory->expects($this->once())->method('create')->willReturn($auth);

        return $factory;
    }

    private function getSecurity(?User $user): Security&MockObject
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);

        return $security;
    }

    private function getSamlUser(): User
    {
        $user = new User();
        $user->setUserIdentifier('tony@example.com');
        $user->setAuth(User::AUTH_SAML);

        return $user;
    }

    public function testMetadataAction(): void
    {
        $expectedXmlString = <<<EOD
            <?xml version="1.0"?>
                <md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" validUntil="2020-07-23T10:26:50Z" cacheDuration="PT604800S" entityID="https://127.0.0.1:8010/auth/saml/metadata">
                    <md:SPSSODescriptor AuthnRequestsSigned="false" WantAssertionsSigned="false" protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">
                        <md:SingleLogoutService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="https://127.0.0.1:8010/auth/saml/logout" />
                        <md:NameIDFormat>urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified</md:NameIDFormat>
                        <md:AssertionConsumerService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST" Location="https://127.0.0.1:8010/auth/saml/acs" index="1" />
                    </md:SPSSODescriptor>
                    <md:Organization>
                       <md:OrganizationName xml:lang="en">Kimai</md:OrganizationName>
                       <md:OrganizationDisplayName xml:lang="en">Kimai</md:OrganizationDisplayName>
                       <md:OrganizationURL xml:lang="en">https://www.kimai.org</md:OrganizationURL>
                    </md:Organization>
                    <md:ContactPerson contactType="technical">
                        <md:GivenName>Kimai Admin</md:GivenName>
                        <md:EmailAddress>kimai-tech@example.com</md:EmailAddress>
                    </md:ContactPerson>
                    <md:ContactPerson contactType="support">
                        <md:GivenName>Kimai Support</md:GivenName>
                        <md:EmailAddress>kimai-support@example.com</md:EmailAddress>
                    </md:ContactPerson>
                </md:EntityDescriptor>
            EOD;

        $oauth = $this->getAuth();

        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();
        $factory->expects($this->once())->method('create')->willReturn($oauth);

        $sut = $this->getSut($factory, $this->getSamlConfiguration());
        $result = $sut->metadataAction();

        self::assertEquals('application/xml', $result->headers->get('Content-Type'));

        $expected = new \DOMDocument();
        $tmp = $expected->loadXML($expectedXmlString);
        self::assertTrue($tmp);

        $actual = new \DOMDocument();
        $tmp = $actual->loadXML($result->getContent());
        self::assertTrue($tmp);

        // the "validUntil" attribute in the outer node changes per request
        self::assertEquals($expected->firstChild->firstChild, $actual->firstChild->firstChild);
    }

    public function testLoginActionThrowsErrorOnSecurityErrorAttribute(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('My test error');

        $request = new Request();
        $request->setSession($this->createMock(SessionInterface::class));
        $request->attributes->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, new \Exception('My test error'));

        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();

        $sut = $this->getSut($factory, $this->getSamlConfiguration());
        $sut->loginAction($request);
    }

    public function testLoginActionThrowsExceptionOnDisabledSaml(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('SAML deactivated');

        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();

        $sut = $this->getSut($factory, $this->getSamlConfiguration(false));
        $sut->loginAction(new Request());
    }

    public function testMetadataActionThrowsExceptionOnDisabledSaml(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('SAML deactivated');

        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();

        $sut = $this->getSut($factory, $this->getSamlConfiguration(false));
        $sut->metadataAction();
    }

    public function testLoginActionRemembersLoginInCookie(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('login')->with('/route/homepage', [], false, false, true)->willReturn('https://idp.example.com/sso?SAMLRequest=foo');
        $auth->expects($this->once())->method('getLastRequestID')->willReturn('ONELOGIN_12345');

        $security = $this->getSecurity(null);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('secured_area', 'user_checker'));

        $request = Request::create('https://kimai.example.com/auth/saml/login');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security);
        $response = $sut->loginAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://idp.example.com/sso?SAMLRequest=foo', $response->getTargetUrl());

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame(SamlRequestStorage::COOKIE_NAME, $cookies[0]->getName());
        self::assertSame('ONELOGIN_12345', $cookies[0]->getValue());
    }

    public function testLogoutActionWithoutSamlMessageUsesRegularLogout(): void
    {
        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();
        $factory->expects($this->never())->method('create');

        $security = $this->getSecurity($this->getSamlUser());
        $security->expects($this->never())->method('logout');

        $sut = $this->getSut($factory, $this->getSamlConfiguration(), $security);
        $response = $sut->logoutAction(new Request());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/route/logout', $response->getTargetUrl());
    }

    /**
     * php-saml redirects to the RelayState, if the identity provider has no logout URL.
     */
    public function testLogoutActionRejectsLogoutRequestWithoutLogoutUrlOfIdentityProvider(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('getSLOResponseUrl')->willReturn(null);
        $auth->expects($this->never())->method('processSLO');

        $security = $this->getSecurity($this->getSamlUser());
        $security->expects($this->never())->method('logout');

        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('SAML logout is not configured');

        $sut->logoutAction(new Request(['SAMLRequest' => 'foo', 'RelayState' => 'https://attacker.example.org/']));
    }

    public function testLogoutActionRejectsInvalidLogoutRequest(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('getSLOResponseUrl')->willReturn('https://idp.example.com/slo');
        $auth->expects($this->once())->method('processSLO')->with(true, null, false, null, true)->willReturn(null);
        $auth->expects($this->once())->method('getErrors')->willReturn(['invalid_logout_request']);
        $auth->expects($this->once())->method('getLastErrorReason')->willReturn('Signature validation failed. Logout Request rejected');

        $security = $this->getSecurity($this->getSamlUser());
        $security->expects($this->never())->method('logout');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('SAML logout failed: Signature validation failed. Logout Request rejected');

        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security, $logger);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Invalid SAML logout request');

        $sut->logoutAction(new Request(['SAMLRequest' => 'foo']));
    }

    public function testLogoutActionRejectsLogoutRequestThatCannotBeProcessed(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('getSLOResponseUrl')->willReturn('https://idp.example.com/slo');
        $auth->expects($this->once())->method('processSLO')->willThrowException(new \ValueError('DOMDocument::loadXML(): Argument #1 ($source) must not be empty'));

        $security = $this->getSecurity($this->getSamlUser());
        $security->expects($this->never())->method('logout');

        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Invalid SAML logout request');

        $sut->logoutAction(new Request(['SAMLRequest' => 'x']));
    }

    public function testLogoutActionTerminatesSessionOfSamlUser(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('getSLOResponseUrl')->willReturn('https://idp.example.com/slo');
        // php-saml must neither delete the session nor redirect on its own
        $auth->expects($this->once())->method('processSLO')->with(true, null, false, null, true)->willReturn('https://idp.example.com/slo?SAMLResponse=foo');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);

        $request = new Request(['SAMLRequest' => 'foo']);
        $logoutResponse = new RedirectResponse('https://idp.example.com/slo?SAMLResponse=foo');

        $security = $this->getSecurity($this->getSamlUser());
        $security
            ->expects($this->once())
            ->method('logout')
            ->with(false)
            ->willReturnCallback(static function () use ($request, $logoutResponse): RedirectResponse {
                // the SamlLogoutSubscriber uses this URL for the response of the logout
                self::assertSame('https://idp.example.com/slo?SAMLResponse=foo', $request->attributes->get(SamlLogoutSubscriber::LOGOUT_URL));

                return $logoutResponse;
            });

        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security);

        self::assertSame($logoutResponse, $sut->logoutAction($request));
    }

    public static function getUsersWithoutSamlSession(): iterable
    {
        yield 'not logged in' => [null];
        yield 'internal user' => [(new User())->setAuth(User::AUTH_INTERNAL)];
        yield 'LDAP user' => [(new User())->setAuth(User::AUTH_LDAP)];
    }

    #[DataProvider('getUsersWithoutSamlSession')]
    public function testLogoutActionAnswersLogoutRequestWithoutSamlSession(?User $user): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('getSLOResponseUrl')->willReturn('https://idp.example.com/slo');
        $auth->expects($this->once())->method('processSLO')->willReturn('https://idp.example.com/slo?SAMLResponse=foo');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);

        $security = $this->getSecurity($user);
        $security->expects($this->never())->method('logout');

        $request = new Request(['SAMLRequest' => 'foo']);
        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security);
        $response = $sut->logoutAction($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://idp.example.com/slo?SAMLResponse=foo', $response->getTargetUrl());
        self::assertFalse($request->attributes->has(SamlLogoutSubscriber::LOGOUT_URL));
    }

    public static function getLogoutResponseResults(): iterable
    {
        yield 'valid' => [[], null];
        yield 'invalid' => [['invalid_logout_response'], 'Signature validation failed. Logout Response rejected'];
        yield 'not successful' => [['logout_not_success'], null];
    }

    /**
     * The session was terminated before Kimai sent the logout request, so a logout response never changes it.
     */
    #[DataProvider('getLogoutResponseResults')]
    public function testLogoutActionRedirectsAfterLogoutResponse(array $errors, ?string $reason): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->never())->method('getSLOResponseUrl');
        $auth->expects($this->once())->method('processSLO')->with(true, null, false, null, true)->willReturn(null);
        $auth->expects($this->once())->method('getErrors')->willReturn($errors);
        $auth->method('getLastErrorReason')->willReturn($reason);

        $security = $this->getSecurity($this->getSamlUser());
        $security->expects($this->never())->method('logout');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(\count($errors) > 0 ? $this->once() : $this->never())->method('warning')->with('SAML logout failed: ' . $reason);

        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security, $logger);
        $response = $sut->logoutAction(new Request(['SAMLResponse' => 'foo', 'RelayState' => 'https://attacker.example.org/']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/route/homepage', $response->getTargetUrl());
    }

    public function testLogoutActionRedirectsAfterLogoutResponseThatCannotBeProcessed(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processSLO')->willThrowException(new \ValueError('DOMDocument::loadXML(): Argument #1 ($source) must not be empty'));

        $security = $this->getSecurity($this->getSamlUser());
        $security->expects($this->never())->method('logout');

        $sut = $this->getSut($this->getAuthFactory($auth), $this->getSamlConfiguration(), $security);
        $response = $sut->logoutAction(new Request(['SAMLResponse' => 'x']));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/route/homepage', $response->getTargetUrl());
    }

    public function testLogoutActionThrowsExceptionOnDisabledSaml(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('SAML deactivated');

        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();

        $sut = $this->getSut($factory, $this->getSamlConfiguration(false));
        $sut->logoutAction(new Request());
    }

    public function testAcsActionThrowsExceptionOnDisabledSaml(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('SAML deactivated');

        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();

        $sut = $this->getSut($factory, $this->getSamlConfiguration(false));
        $sut->assertionConsumerServiceAction();
    }
}
