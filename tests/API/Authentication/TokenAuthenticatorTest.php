<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\API\Authentication;

use App\API\Authentication\TokenAuthenticator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

#[CoversClass(TokenAuthenticator::class)]
#[Group('legacy')]
class TokenAuthenticatorTest extends TestCase
{
    private function getSut(): TokenAuthenticator
    {
        return new TokenAuthenticator(
            new RateLimiterFactory(['id' => 'foo', 'policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 minute'], new InMemoryStorage()),
        );
    }

    public function testSupports(): void
    {
        $sut = $this->getSut();

        $request = new Request([], [], [], [], [], ['REQUEST_URI' => '/api/fooo']);
        self::assertFalse($sut->supports($request));

        // deprecated API passwords are rejected
        $request = new Request([], [], [], [], [], ['REQUEST_URI' => '/api/fooo', 'HTTP_X-AUTH-USER' => 'foo', 'HTTP_X-AUTH-TOKEN' => 'bar']);
        self::assertFalse($sut->supports($request));

        // still rejected after the rate limit (which prevents log spam) is exceeded
        for ($i = 0; $i < 15; $i++) {
            self::assertFalse($sut->supports($request));
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function getDeprecationUrls(): iterable
    {
        yield 'plain' => ['/api/fooo', true];
        // the router decodes the path, so these reach the API controllers as well
        yield 'encoded first character' => ['/%61pi/fooo', true];
        yield 'encoded prefix' => ['/%61%70%69/fooo', true];
        yield 'encoded slash' => ['/api%2Ffooo', true];
        yield 'frontend' => ['/en/timesheet/', false];
    }

    #[DataProvider('getDeprecationUrls')]
    public function testSupportsLogsDeprecatedApiPassword(string $uri, bool $expected): void
    {
        $sut = $this->getSut();

        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $request = new Request([], [], [], [], [], ['REQUEST_URI' => $uri, 'HTTP_X-AUTH-USER' => 'foo', 'HTTP_X-AUTH-TOKEN' => 'bar']);
            self::assertFalse($sut->supports($request));
        } finally {
            restore_error_handler();
        }

        self::assertSame($expected ? ['Rejected deprecated API password. Upgrade your APP to use API tokens instead.'] : [], $deprecations);
    }

    public function testAuthenticateIsRejected(): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->expectExceptionMessage('Rejected deprecated API password. Upgrade your APP to use API tokens instead.');

        $sut = $this->getSut();

        $request = new Request([], [], [], [], [], ['REQUEST_URI' => '/api/fooo', 'HTTP_X-AUTH-USER' => 'foo', 'HTTP_X-AUTH-TOKEN' => 'bar']);
        $sut->authenticate($request);
    }

    public function testOnAuthenticationSuccess(): void
    {
        $sut = $this->getSut();

        self::assertNull($sut->onAuthenticationSuccess(new Request(), $this->createMock(TokenInterface::class), 'api'));
    }

    public function testOnAuthenticationFailure(): void
    {
        $sut = $this->getSut();

        $response = $sut->onAuthenticationFailure(new Request(), new BadCredentialsException('foo'));
        self::assertEquals(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertEquals('{"message":"Invalid credentials"}', $response->getContent());

        $response = $sut->onAuthenticationFailure(new Request(), new CustomUserMessageAuthenticationException('bar'));
        self::assertEquals(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertEquals('{"message":"bar"}', $response->getContent());
    }
}
