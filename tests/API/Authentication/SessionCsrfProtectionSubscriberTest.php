<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\API\Authentication;

use App\API\Authentication\SessionCsrfProtectionSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

#[CoversClass(SessionCsrfProtectionSubscriber::class)]
class SessionCsrfProtectionSubscriberTest extends TestCase
{
    private function getSut(string $firewall = 'secured_area'): SessionCsrfProtectionSubscriber
    {
        $security = $this->createMock(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig($firewall, 'user_checker'));

        return new SessionCsrfProtectionSubscriber($security);
    }

    /**
     * @param array<string, string> $headers
     */
    private function createEvent(string $method, string $uri, array $headers = [], int $requestType = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create($uri, $method, [], [], [], $server);

        return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, $requestType);
    }

    public function testGetSubscribedEvents(): void
    {
        $events = SessionCsrfProtectionSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(KernelEvents::REQUEST, $events);
        /** @var string $methodName */
        $methodName = $events[KernelEvents::REQUEST][0];
        self::assertTrue(method_exists(SessionCsrfProtectionSubscriber::class, $methodName));
        // must run before the firewall
        self::assertGreaterThan(8, $events[KernelEvents::REQUEST][1]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, string>}>
     */
    public static function getAllowedRequests(): iterable
    {
        yield 'GET' => ['GET', '/api/users', []];
        yield 'HEAD' => ['HEAD', '/api/users', []];
        yield 'OPTIONS' => ['OPTIONS', '/api/users', []];
        yield 'non API URL' => ['POST', '/en/admin/user/create', []];
        yield 'API prefix without slash' => ['POST', '/api-foo', []];
        yield 'same-origin' => ['POST', '/api/users', ['Sec-Fetch-Site' => 'same-origin']];
        yield 'same-origin with header' => ['POST', '/api/users', ['Sec-Fetch-Site' => 'same-origin', 'X-Requested-With' => 'Kimai']];
        yield 'fallback X-Requested-With Kimai' => ['POST', '/api/users', ['X-Requested-With' => 'Kimai']];
        yield 'fallback DELETE' => ['DELETE', '/api/users/1', ['X-Requested-With' => 'Kimai']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('getAllowedRequests')]
    public function testAllowedRequests(string $method, string $uri, array $headers): void
    {
        $event = $this->createEvent($method, $uri, $headers);
        $this->getSut()->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, string>}>
     */
    public static function getBlockedRequests(): iterable
    {
        yield 'POST without headers' => ['POST', '/api/users', []];
        yield 'PATCH without headers' => ['PATCH', '/api/users/1', []];
        yield 'DELETE without headers' => ['DELETE', '/api/users/1', []];
        yield 'PUT without headers' => ['PUT', '/api/users/1', []];
        yield 'empty X-Requested-With' => ['POST', '/api/users', ['X-Requested-With' => '']];
        yield 'X-Requested-With XMLHttpRequest' => ['PATCH', '/api/users/1', ['X-Requested-With' => 'XMLHttpRequest']];
        yield 'same-site' => ['POST', '/api/users', ['Sec-Fetch-Site' => 'same-site']];
        yield 'cross-site' => ['POST', '/api/users', ['Sec-Fetch-Site' => 'cross-site']];
        yield 'none' => ['POST', '/api/users', ['Sec-Fetch-Site' => 'none']];
        // the custom header must not override the browser-provided information
        yield 'same-site with header' => ['POST', '/api/users', ['Sec-Fetch-Site' => 'same-site', 'X-Requested-With' => 'Kimai']];
        yield 'cross-site with header' => ['POST', '/api/teams/1/members/2', ['Sec-Fetch-Site' => 'cross-site', 'X-Requested-With' => 'Kimai']];
        // the router decodes the path, so encoded variants reach the API controllers as well
        yield 'encoded first character' => ['POST', '/%61pi/users', []];
        yield 'encoded prefix' => ['POST', '/%61%70%69/users', []];
        yield 'encoded slash' => ['POST', '/api%2Fusers', []];
        yield 'encoded cross-site' => ['POST', '/%61pi/users', ['Sec-Fetch-Site' => 'same-site']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('getBlockedRequests')]
    public function testBlockedRequests(string $method, string $uri, array $headers): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->getSut()->onKernelRequest($this->createEvent($method, $uri, $headers));
    }

    public function testTokenFirewallIsIgnored(): void
    {
        $event = $this->createEvent('POST', '/api/users', ['Sec-Fetch-Site' => 'cross-site']);
        $this->getSut('api')->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    public function testSubRequestIsIgnored(): void
    {
        $event = $this->createEvent('POST', '/api/users', [], HttpKernelInterface::SUB_REQUEST);
        $this->getSut()->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }
}
