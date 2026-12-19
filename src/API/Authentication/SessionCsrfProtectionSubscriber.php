<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\API\Authentication;

use App\Constants;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The frontend uses the API with the browser session, which makes these requests vulnerable to CSRF.
 * SameSite cookies do not help against requests from other subdomains of the same registrable domain,
 * so state-changing API requests authenticated by session must prove that they originate from Kimai itself.
 *
 * Requests authenticated with an API token are not affected, as the browser never adds these automatically.
 */
final class SessionCsrfProtectionSubscriber implements EventSubscriberInterface
{
    /**
     * The name of the stateless firewall in security.yaml, which handles all token-based API requests.
     */
    private const API_FIREWALL = 'api';

    public function __construct(private readonly Security $security)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // run before the firewall (priority 8), so a forged request never reaches authentication
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 9],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if ($request->isMethodSafe()) {
            return;
        }

        // the router decodes the path before matching, e.g. "/%61pi/users" is dispatched to "/api/users"
        if (!str_starts_with(rawurldecode($request->getPathInfo()), '/api/')) {
            return;
        }

        if ($this->security->getFirewallConfig($request)?->getName() === self::API_FIREWALL) {
            return;
        }

        // Fetch Metadata is set by the browser and cannot be forged by a website.
        // All current browsers send it, but only to secure origins (HTTPS and localhost).
        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if ($fetchSite !== null) {
            if ($fetchSite === 'same-origin') {
                return;
            }

            throw new AccessDeniedHttpException('Cross-origin API request with session authentication');
        }

        // Fallback for plain HTTP installations and older browsers: HTML forms cannot set custom headers
        // and cross-origin JavaScript would need a CORS preflight, which Kimai does not allow.
        if ($request->headers->get('X-Requested-With', '') === Constants::SOFTWARE) {
            return;
        }

        throw new AccessDeniedHttpException('API request with session authentication requires the X-Requested-With header');
    }
}
