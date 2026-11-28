<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\RouteIntegerRangeSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

#[CoversClass(RouteIntegerRangeSubscriber::class)]
class RouteIntegerRangeSubscriberTest extends TestCase
{
    public function testGetSubscribedEvents(): void
    {
        $events = RouteIntegerRangeSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(KernelEvents::REQUEST, $events);
    }

    /**
     * @param array<string, mixed> $routeParams
     */
    private function createEvent(array $routeParams): RequestEvent
    {
        $request = new Request();
        $request->attributes->set('_route_params', $routeParams);

        return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    public function testValidParametersAreIgnored(): void
    {
        $sut = new RouteIntegerRangeSubscriber();
        $sut->onKernelRequest($this->createEvent(['id' => '2147483647', 'name' => 'foo', 'page' => 1]));
        $sut->onKernelRequest($this->createEvent([]));
        $this->expectNotToPerformAssertions();
    }

    public function testOutOfRangeIdThrowsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $sut = new RouteIntegerRangeSubscriber();
        $sut->onKernelRequest($this->createEvent(['id' => (string) PHP_INT_MAX]));
    }
}
