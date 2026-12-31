<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class SamlLogoutSubscriber implements EventSubscriberInterface
{
    /**
     * Request attribute with the URL of the identity provider, which is used to answer its logout request.
     * It is set by the SAML logout endpoint, after the request was validated.
     */
    public const LOGOUT_URL = '_saml_logout_url';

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
        $request = $event->getRequest();

        $url = $request->attributes->get(self::LOGOUT_URL);
        if (\is_string($url) && $url !== '') {
            $event->setResponse(new RedirectResponse($url));

            return;
        }

        $token = $event->getToken();

        if (!$token instanceof SamlToken) {
            return;
        }

        $samlAuth = $this->samlAuth->create();
        $url = null;

        // php-saml must not redirect on its own ($stay = true): it would exit() and Symfony could not send
        // the logout response, which deletes the session and remember-me cookies
        if ($request->query->has('SAMLResponse') || $request->query->has('SAMLRequest')) {
            // php-saml redirects to the RelayState of a logout request if the identity provider has no logout URL:
            // the request must not be processed then, as this would be an open redirect
            if ($request->query->has('SAMLResponse') || !empty($samlAuth->getSLOResponseUrl())) {
                try {
                    $url = $samlAuth->processSLO(false, null, false, null, true);
                } catch (\Throwable) {
                    // a message that cannot be decoded or parsed must not prevent the logout
                }
            }
        } elseif (!empty($samlAuth->getSLOurl())) {
            $sessionIndex = $token->hasAttribute('sessionIndex') ? $token->getAttribute('sessionIndex') : null;
            // sessions which were started before the NameID was stored only know the user identifier
            $nameId = $this->getStringAttribute($token, 'nameId') ?? $token->getUserIdentifier();
            $url = $samlAuth->logout(null, [], $nameId, $sessionIndex, true, $this->getStringAttribute($token, 'nameIdFormat'));
        }

        if (\is_string($url) && $url !== '') {
            $event->setResponse(new RedirectResponse($url));
        }
    }

    private function getStringAttribute(SamlToken $token, string $name): ?string
    {
        $value = $token->hasAttribute($name) ? $token->getAttribute($name) : null;

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
