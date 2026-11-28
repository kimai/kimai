<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\EventSubscriber;

use App\Doctrine\Identifier;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Numeric route parameters are used as database IDs, which are stored as 32-bit integers.
 *
 * MySQL silently returns "no result" for out-of-range values, while PostgreSQL raises an
 * error (and aborts the running transaction). Answer such requests with a 404 on every
 * database, before any query is executed.
 */
final class RouteIntegerRangeSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            // after the RouterListener (32), before security and param converters
            KernelEvents::REQUEST => ['onKernelRequest', 31],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $routeParams = $event->getRequest()->attributes->get('_route_params');

        if (!\is_array($routeParams)) {
            return;
        }

        foreach ($routeParams as $value) {
            if (\is_string($value) && Identifier::isOutOfRange($value)) {
                throw new NotFoundHttpException('Invalid ID');
            }
        }
    }
}
