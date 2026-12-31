<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Saml;

use App\Entity\User;
use App\Saml\SamlAuthFactory;
use App\Saml\SamlLogoutSubscriber;
use App\Saml\SamlToken;
use App\Tests\Mocks\Saml\SamlAuthFactoryFactory;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Event\LogoutEvent;

#[CoversClass(SamlLogoutSubscriber::class)]
class SamlLogoutSubscriberTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_GET['SAMLRequest'], $_GET['SAMLResponse'], $_GET['RelayState'], $_REQUEST['RelayState']);
    }

    public function testLogout(): void
    {
        $auth = $this->getMockBuilder(Auth::class)->disableOriginalConstructor()->getMock();
        $auth->expects($this->never())->method('processSLO');
        $auth->expects($this->once())->method('getSLOurl')->willReturn('');
        $auth->expects($this->never())->method('logout');

        $event = new LogoutEvent(new Request(), new SamlToken(new User(), 'secured_area', []));
        $this->createSut($auth)->logout($event);

        self::assertNull($event->getResponse());
    }

    public function testLogoutWithProcessedLogoutRequestRedirectsViaResponse(): void
    {
        $auth = $this->getMockBuilder(Auth::class)->disableOriginalConstructor()->getMock();
        $auth->expects($this->once())->method('getSLOResponseUrl')->willReturn('https://idp.example.com/slo');
        $auth->expects($this->once())->method('processSLO')->with(false, null, false, null, true)->willReturn('https://idp.example.com/slo?SAMLResponse=foo');
        $auth->expects($this->never())->method('getSLOurl');
        $auth->expects($this->never())->method('logout');

        $event = new LogoutEvent(new Request(['SAMLRequest' => 'foo']), new SamlToken(new User(), 'secured_area', []));
        $this->createSut($auth)->logout($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://idp.example.com/slo?SAMLResponse=foo', $response->getTargetUrl());
    }

    /**
     * php-saml redirects to the RelayState, if the identity provider has no logout URL.
     */
    public function testLogoutRequestIsNotProcessedWithoutLogoutUrlOfIdentityProvider(): void
    {
        $auth = $this->getMockBuilder(Auth::class)->disableOriginalConstructor()->getMock();
        $auth->expects($this->once())->method('getSLOResponseUrl')->willReturn(null);
        $auth->expects($this->never())->method('processSLO');
        $auth->expects($this->never())->method('logout');

        $request = new Request(['SAMLRequest' => 'foo', 'RelayState' => 'https://attacker.example.org/']);
        $event = new LogoutEvent($request, new SamlToken(new User(), 'secured_area', []));
        $this->createSut($auth)->logout($event);

        self::assertNull($event->getResponse());
    }

    public function testLogoutRequestDoesNotRedirectToRelayState(): void
    {
        $xml = '<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_logout1" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '">'
            . '<saml:Issuer>https://accounts.google.com/o/saml2?idpid=</saml:Issuer>'
            . '<saml:NameID>tony@example.com</saml:NameID>'
            . '</samlp:LogoutRequest>';

        $query = ['SAMLRequest' => base64_encode((string) gzdeflate($xml)), 'RelayState' => 'https://attacker.example.org/'];
        // php-saml reads the superglobals
        $_GET['SAMLRequest'] = $query['SAMLRequest'];
        $_GET['RelayState'] = $_REQUEST['RelayState'] = $query['RelayState'];

        // a real connection, whose identity provider has no logout URL
        $factory = (new SamlAuthFactoryFactory($this))->create();
        self::assertNull($factory->create()->getSLOResponseUrl());

        $event = new LogoutEvent(new Request($query), new SamlToken(new User(), 'secured_area', []));
        (new SamlLogoutSubscriber($factory))->logout($event);

        self::assertNull($event->getResponse());
    }

    public function testLogoutResponseIsProcessed(): void
    {
        $auth = $this->getMockBuilder(Auth::class)->disableOriginalConstructor()->getMock();
        $auth->expects($this->never())->method('getSLOResponseUrl');
        $auth->expects($this->once())->method('processSLO')->with(false, null, false, null, true)->willReturn(null);
        $auth->expects($this->never())->method('logout');

        $event = new LogoutEvent(new Request(['SAMLResponse' => 'foo']), new SamlToken(new User(), 'secured_area', []));
        $this->createSut($auth)->logout($event);

        self::assertNull($event->getResponse());
    }

    public function testLogoutIgnoresMessageThatCannotBeProcessed(): void
    {
        $auth = $this->getMockBuilder(Auth::class)->disableOriginalConstructor()->getMock();
        $auth->expects($this->once())->method('processSLO')->willThrowException(new \ValueError('DOMDocument::loadXML(): Argument #1 ($source) must not be empty'));
        $auth->expects($this->never())->method('logout');

        $event = new LogoutEvent(new Request(['SAMLResponse' => 'x']), new SamlToken(new User(), 'secured_area', []));
        $this->createSut($auth)->logout($event);

        self::assertNull($event->getResponse());
    }

    public function testLogoutWithWrongTokenWillNotCallMethods(): void
    {
        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();
        $factory->expects($this->never())->method('create');

        $event = new LogoutEvent(new Request(), new UsernamePasswordToken(new User(), 'test'));
        (new SamlLogoutSubscriber($factory))->logout($event);

        self::assertNull($event->getResponse());
    }

    public function testLogoutRedirectsToUrlOfLogoutEndpoint(): void
    {
        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();
        $factory->expects($this->never())->method('create');

        $request = new Request(['SAMLRequest' => 'foo']);
        $request->attributes->set(SamlLogoutSubscriber::LOGOUT_URL, 'https://idp.example.com/slo?SAMLResponse=foo');

        // a session that was restored from the remember-me cookie has no SamlToken
        $event = new LogoutEvent($request, new UsernamePasswordToken(new User(), 'test'));
        (new SamlLogoutSubscriber($factory))->logout($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://idp.example.com/slo?SAMLResponse=foo', $response->getTargetUrl());
    }

    public function testLogoutWithLogoutUrl(): void
    {
        $auth = $this->getMockBuilder(Auth::class)->disableOriginalConstructor()->getMock();
        $auth->expects($this->never())->method('processSLO');
        $auth->expects($this->once())->method('getSLOurl')->willReturn('/logout');
        $auth->expects($this->once())->method('logout')->willReturnCallback(function (): string {
            $args = \func_get_args();
            self::assertNull($args[0]);
            self::assertEquals([], $args[1]);
            // sessions which were started before the NameID was stored
            self::assertEquals('tony', $args[2]);
            self::assertEquals('foo-bar', $args[3]);
            // php-saml must not redirect and exit() on its own
            self::assertTrue($args[4]);
            self::assertNull($args[5]);

            return 'https://idp.example.com/slo?SAMLRequest=foo';
        });

        $user = new User();
        $user->setUserIdentifier('tony');
        $token = new SamlToken($user, 'secured_area', []);
        $token->setAttribute('sessionIndex', 'foo-bar');

        $event = new LogoutEvent(new Request(), $token);
        $this->createSut($auth)->logout($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://idp.example.com/slo?SAMLRequest=foo', $response->getTargetUrl());
    }

    public function testLogoutSendsNameIdOfLogin(): void
    {
        $auth = $this->getMockBuilder(Auth::class)->disableOriginalConstructor()->getMock();
        $auth->expects($this->once())->method('getSLOurl')->willReturn('https://idp.example.com/slo');
        $auth
            ->expects($this->once())
            ->method('logout')
            ->with(null, [], '_transient-name-id', 'foo-bar', true, Constants::NAMEID_TRANSIENT)
            ->willReturn('https://idp.example.com/slo?SAMLRequest=foo');

        $user = new User();
        $user->setUserIdentifier('tony');
        $token = new SamlToken($user, 'secured_area', []);
        $token->setAttribute('sessionIndex', 'foo-bar');
        $token->setAttribute('nameId', '_transient-name-id');
        $token->setAttribute('nameIdFormat', Constants::NAMEID_TRANSIENT);

        $event = new LogoutEvent(new Request(), $token);
        $this->createSut($auth)->logout($event);

        self::assertInstanceOf(RedirectResponse::class, $event->getResponse());
    }

    private function createSut(Auth $auth): SamlLogoutSubscriber
    {
        $factory = $this->getMockBuilder(SamlAuthFactory::class)->disableOriginalConstructor()->getMock();
        $factory->expects($this->once())->method('create')->willReturn($auth);

        return new SamlLogoutSubscriber($factory);
    }
}
