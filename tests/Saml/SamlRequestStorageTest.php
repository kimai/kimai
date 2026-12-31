<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Saml;

use App\Saml\SamlRequestStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(SamlRequestStorage::class)]
class SamlRequestStorageTest extends TestCase
{
    public static function getCookieValues(): iterable
    {
        yield 'no cookie' => [null, []];
        yield 'empty cookie' => ['', []];
        yield 'one login' => ['ONELOGIN_1', ['ONELOGIN_1']];
        yield 'multiple logins' => ['ONELOGIN_1,ONELOGIN_2', ['ONELOGIN_1', 'ONELOGIN_2']];
        yield 'duplicates are removed' => ['ONELOGIN_1,ONELOGIN_1', ['ONELOGIN_1']];
        yield 'invalid values are ignored' => ['ONELOGIN_1,,<script>, ONELOGIN_2,' . str_repeat('a', 101), ['ONELOGIN_1']];
        yield 'only the latest logins are used' => ['a,b,c,d,e,f,g', ['c', 'd', 'e', 'f', 'g']];
    }

    #[DataProvider('getCookieValues')]
    public function testGetRequestIds(?string $cookie, array $expected): void
    {
        self::assertSame($expected, (new SamlRequestStorage())->getRequestIds($this->createRequest($cookie)));
    }

    public function testAddRequestIdSetsCookieForCrossSiteRequests(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->addRequestId($this->createRequest(), $response, 'ONELOGIN_1');

        $cookie = $this->getCookie($response);
        self::assertSame('__Host-KIMAI_SAML', $cookie->getName());
        self::assertSame('ONELOGIN_1', $cookie->getValue());
        // the identity provider sends the response with a cross-site POST request
        self::assertSame(Cookie::SAMESITE_NONE, $cookie->getSameSite());
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        // required by the "__Host-" prefix
        self::assertSame('/', $cookie->getPath());
        self::assertNull($cookie->getDomain());
        self::assertGreaterThan(time() + 3500, $cookie->getExpiresTime());
        self::assertLessThanOrEqual(time() + 3600, $cookie->getExpiresTime());
    }

    public function testAddRequestIdKeepsPendingLogins(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->addRequestId($this->createRequest('ONELOGIN_1,ONELOGIN_2'), $response, 'ONELOGIN_3');

        self::assertSame('ONELOGIN_1,ONELOGIN_2,ONELOGIN_3', $this->getCookie($response)->getValue());
    }

    public function testAddRequestIdRemovesOldestLogin(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->addRequestId($this->createRequest('a,b,c,d,e'), $response, 'b');

        self::assertSame('a,c,d,e,b', $this->getCookie($response)->getValue());

        $response = new Response();
        (new SamlRequestStorage())->addRequestId($this->createRequest('a,b,c,d,e'), $response, 'f');

        self::assertSame('b,c,d,e,f', $this->getCookie($response)->getValue());
    }

    public function testAddRequestIdIgnoresInvalidId(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->addRequestId($this->createRequest(), $response, 'ONELOGIN_1,ONELOGIN_2');

        self::assertCount(0, $response->headers->getCookies());
    }

    /**
     * Browsers do not accept SameSite=None cookies without the Secure attribute.
     */
    public function testAddRequestIdSetsNoCookieWithoutHttps(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->addRequestId(Request::create('http://kimai.example.com/auth/saml/login'), $response, 'ONELOGIN_1');

        self::assertCount(0, $response->headers->getCookies());
    }

    public function testRemoveRequestIdsKeepsOtherLogins(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->removeRequestIds($this->createRequest('ONELOGIN_1,ONELOGIN_2,ONELOGIN_3'), $response, ['ONELOGIN_2']);

        self::assertSame('ONELOGIN_1,ONELOGIN_3', $this->getCookie($response)->getValue());
    }

    public function testRemoveRequestIdsDeletesCookieAfterLastLogin(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->removeRequestIds($this->createRequest('ONELOGIN_1'), $response, ['ONELOGIN_1']);

        $cookie = $this->getCookie($response);
        self::assertTrue($cookie->isCleared());
        self::assertSame('/', $cookie->getPath());
        self::assertTrue($cookie->isSecure());
        self::assertSame(Cookie::SAMESITE_NONE, $cookie->getSameSite());
    }

    public function testRemoveRequestIdsDoesNothingForUnknownLogin(): void
    {
        $response = new Response();
        (new SamlRequestStorage())->removeRequestIds($this->createRequest('ONELOGIN_1'), $response, ['ONELOGIN_2']);
        (new SamlRequestStorage())->removeRequestIds($this->createRequest(), $response, ['ONELOGIN_2']);

        self::assertCount(0, $response->headers->getCookies());
    }

    private function createRequest(?string $cookie = null): Request
    {
        $request = Request::create('https://kimai.example.com/auth/saml/login');
        if ($cookie !== null) {
            $request->cookies->set(SamlRequestStorage::COOKIE_NAME, $cookie);
        }

        return $request;
    }

    private function getCookie(Response $response): Cookie
    {
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);

        return $cookies[0];
    }
}
