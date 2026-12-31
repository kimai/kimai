<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers the IDs of the SAML logins that were started in a browser, so the SamlAuthenticator can verify
 * that a SAML response answers one of them.
 *
 * The session cannot be used for that: the identity provider sends the response with a cross-site POST request,
 * which does not include the session cookie (SameSite=Lax). This cookie uses SameSite=None, which browsers only
 * accept for HTTPS, therefore logins cannot be remembered when Kimai is used with plain HTTP.
 *
 * @final
 */
class SamlRequestStorage
{
    /**
     * The "__Host-" prefix prevents other hosts (e.g. sibling subdomains) from setting this cookie.
     */
    public const COOKIE_NAME = '__Host-KIMAI_SAML';
    /**
     * A login can be started in multiple browser tabs at the same time.
     */
    private const MAX_REQUESTS = 5;
    /**
     * Time in seconds, which a user has to finish the login at the identity provider.
     */
    private const LIFETIME = 3600;

    /**
     * @return list<string>
     */
    public function getRequestIds(Request $request): array
    {
        $value = $request->cookies->get(self::COOKIE_NAME);
        if (!\is_string($value) || $value === '') {
            return [];
        }

        $requestIds = [];
        foreach (explode(',', $value) as $requestId) {
            if ($this->isValidRequestId($requestId) && !\in_array($requestId, $requestIds, true)) {
                $requestIds[] = $requestId;
            }
        }

        return \array_slice($requestIds, -self::MAX_REQUESTS);
    }

    public function addRequestId(Request $request, Response $response, string $requestId): void
    {
        if (!$request->isSecure() || !$this->isValidRequestId($requestId)) {
            return;
        }

        $requestIds = array_values(array_diff($this->getRequestIds($request), [$requestId]));
        $requestIds[] = $requestId;

        $this->setCookie($response, \array_slice($requestIds, -self::MAX_REQUESTS));
    }

    /**
     * @param array<string> $requestIds
     */
    public function removeRequestIds(Request $request, Response $response, array $requestIds): void
    {
        $existing = $this->getRequestIds($request);
        $remaining = array_values(array_diff($existing, $requestIds));

        if (\count($remaining) === \count($existing)) {
            return;
        }

        $this->setCookie($response, $remaining);
    }

    /**
     * @param list<string> $requestIds
     */
    private function setCookie(Response $response, array $requestIds): void
    {
        if (\count($requestIds) === 0) {
            $response->headers->clearCookie(self::COOKIE_NAME, '/', null, true, true, Cookie::SAMESITE_NONE);

            return;
        }

        $response->headers->setCookie(
            Cookie::create(self::COOKIE_NAME, implode(',', $requestIds), time() + self::LIFETIME, '/', null, true, true, false, Cookie::SAMESITE_NONE)
        );
    }

    private function isValidRequestId(string $requestId): bool
    {
        return preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $requestId) === 1;
    }
}
