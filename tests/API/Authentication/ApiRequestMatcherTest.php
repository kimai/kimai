<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\API\Authentication;

use App\API\Authentication\ApiRequestMatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(ApiRequestMatcher::class)]
class ApiRequestMatcherTest extends TestCase
{
    /**
     * @param array<string, string> $server
     */
    private function createRequest(string $uri, array $server = [], bool $withSession = false): Request
    {
        $request = Request::create($uri, 'GET', [], [], [], $server);

        if ($withSession) {
            $session = new Session(new MockArraySessionStorage());
            $request->setSession($session);
            $request->cookies->set($session->getName(), 'foo');
        }

        return $request;
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getNonApiUrls(): iterable
    {
        yield 'homepage' => ['/'];
        yield 'frontend' => ['/en/timesheet/'];
        yield 'API prefix without slash' => ['/api-foo'];
        yield 'API in query string' => ['/en/timesheet/?foo=/api/'];
        yield 'documentation' => ['/api/doc'];
        yield 'documentation json' => ['/api/doc.json'];
        // the router decodes the path, so these are routed to the API documentation as well
        yield 'encoded API prefix documentation' => ['/%61pi/doc'];
        yield 'encoded documentation' => ['/api/%64oc'];
    }

    #[DataProvider('getNonApiUrls')]
    public function testNonApiUrlsAreNotMatched(string $uri): void
    {
        $sut = new ApiRequestMatcher();

        self::assertFalse($sut->matches($this->createRequest($uri)));
        self::assertFalse($sut->matches($this->createRequest($uri, ['HTTP_AUTHORIZATION' => 'Bearer foo'])));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getApiUrls(): iterable
    {
        yield 'plain' => ['/api/users'];
        // the router decodes the path, so these are routed to the API controllers as well
        yield 'encoded first character' => ['/%61pi/users'];
        yield 'encoded prefix' => ['/%61%70%69/users'];
        yield 'encoded slash' => ['/api%2Fusers'];
        yield 'lowercase encoding' => ['/%61%70%69%2fusers'];
    }

    #[DataProvider('getApiUrls')]
    public function testBearerTokenIsMatched(string $uri): void
    {
        $sut = new ApiRequestMatcher();

        // the token wins over an existing session
        self::assertTrue($sut->matches($this->createRequest($uri, ['HTTP_AUTHORIZATION' => 'Bearer foo'])));
        self::assertTrue($sut->matches($this->createRequest($uri, ['HTTP_AUTHORIZATION' => 'Bearer foo'], true)));
    }

    #[DataProvider('getApiUrls')]
    public function testDeprecatedApiPasswordIsMatched(string $uri): void
    {
        $sut = new ApiRequestMatcher();

        $server = ['HTTP_X_AUTH_USER' => 'foo', 'HTTP_X_AUTH_TOKEN' => 'bar'];
        self::assertTrue($sut->matches($this->createRequest($uri, $server)));
        self::assertTrue($sut->matches($this->createRequest($uri, $server, true)));
    }

    #[DataProvider('getApiUrls')]
    public function testRequestWithoutSessionIsMatched(string $uri): void
    {
        $sut = new ApiRequestMatcher();

        self::assertTrue($sut->matches($this->createRequest($uri)));
    }

    #[DataProvider('getApiUrls')]
    public function testRequestWithSessionIsNotMatched(string $uri): void
    {
        $sut = new ApiRequestMatcher();

        // the frontend re-uses the session, these requests are handled by the "secured_area" firewall
        self::assertFalse($sut->matches($this->createRequest($uri, [], true)));
    }

    public function testLowercaseBearerIsNotMatchedWithSession(): void
    {
        $sut = new ApiRequestMatcher();

        self::assertFalse($sut->matches($this->createRequest('/api/users', ['HTTP_AUTHORIZATION' => 'bearer foo'], true)));
    }
}
