<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

use OneLogin\Saml2\Error;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class SamlLogoutSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly SamlAuthFactory $samlAuth)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LogoutEvent::class => 'logout',
        ];
    }

    public function logout(LogoutEvent $event): void
    {
        $token = $event->getToken();

        if (!$token instanceof SamlToken) {
            return;
        }

        $samlAuth = $this->samlAuth->create();
        $url = null;

        // php-saml must not redirect on its own ($stay = true): it would exit() and Symfony could not send
        // the logout response, which deletes the session and remember-me cookies
        try {
            $url = $samlAuth->processSLO(false, null, false, null, true);
        } catch (Error $e) {
            if (!empty($samlAuth->getSLOurl())) {
                $sessionIndex = $token->hasAttribute('sessionIndex') ? $token->getAttribute('sessionIndex') : null;
                $url = $samlAuth->logout(null, [], $token->getUserIdentifier(), $sessionIndex, true);
            }
        }

        if (\is_string($url) && $url !== '') {
            $event->setResponse(new RedirectResponse($url));
        }
    }
}
