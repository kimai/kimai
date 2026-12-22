<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

use App\Configuration\SamlConfigurationInterface;
use App\Entity\User;
use App\Saml\Security\SamlAuthenticationFailureHandler;
use App\Saml\Security\SamlAuthenticationSuccessHandler;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @final
 */
class SamlAuthenticator extends AbstractAuthenticator
{
    /**
     * Fallback lifetime (in seconds) for replay protection, if the assertion has no NotOnOrAfter value.
     */
    private const REPLAY_FALLBACK_LIFETIME = 86400;

    private array $options = [
        'check_path' => 'saml_acs',
        'login_path' => 'saml_login',
        'use_attribute_friendly_name' => false,
    ];

    public function __construct(
        private readonly HttpUtils $httpUtils,
        private readonly SamlAuthenticationSuccessHandler $successHandler,
        private readonly SamlAuthenticationFailureHandler $failureHandler,
        private readonly SamlAuthFactory $samlAuthFactory,
        private readonly SamlProvider $samlProvider,
        private readonly SamlConfigurationInterface $configuration,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'cache.saml')]
        private readonly CacheInterface $cache,
    ) {
    }

    public function supports(Request $request): bool
    {
        if (!$this->configuration->isActivated()) {
            return false;
        }

        if (!$request->isMethod(Request::METHOD_POST)) {
            return false;
        }

        if (!$this->httpUtils->checkRequestPath($request, $this->options['check_path'])) {
            return false;
        }

        return true;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();

        $token = new SamlToken($user, $firewallName, $user->getRoles());
        $token->setUser($user);

        foreach ($passport->getBadges() as $badge) {
            if ($badge instanceof SamlBadge) {
                $token->setAttributes($badge->getSamlLoginAttributes()->getAttributes());
            }
        }

        return $token;
    }

    public function authenticate(Request $request): Passport
    {
        $oneLoginAuth = $this->samlAuthFactory->create();

        $oneLoginAuth->processResponse();

        // file_put_contents(__DIR__ . '/../../var/log/saml.xml', $oneLoginAuth->getLastResponseXML());

        if (\count($oneLoginAuth->getErrors()) > 0) {
            $this->logger->critical('SAML login failed: ' . $oneLoginAuth->getLastErrorReason());
            throw new AuthenticationException($oneLoginAuth->getLastErrorReason());
        }

        if ($this->isReplayedResponse($oneLoginAuth)) {
            $this->logger->critical('SAML login failed: response was already used');
            throw new AuthenticationException('SAML response was already used');
        }

        if (isset($this->options['use_attribute_friendly_name']) && $this->options['use_attribute_friendly_name']) {
            $attributes = $oneLoginAuth->getAttributesWithFriendlyName();
        } else {
            $attributes = $oneLoginAuth->getAttributes();
        }
        $attributes['sessionIndex'] = $oneLoginAuth->getSessionIndex();

        $loginAttributes = new SamlLoginAttributes();
        $loginAttributes->setAttributes($attributes);

        // TODO 3.0 remove method_exists()
        $usernameAttribute = method_exists($this->configuration, 'getUsernameAttribute') ? $this->configuration->getUsernameAttribute() : null;
        if ($usernameAttribute !== null) {
            if (!\array_key_exists($usernameAttribute, $attributes)) {
                $errorMessage = \sprintf("Attribute '%s' not found in SAML data", $usernameAttribute);
                $this->logger->critical($errorMessage);
                throw new AuthenticationException($errorMessage);
            }

            $username = $attributes[$usernameAttribute][0];
        } else {
            $username = $oneLoginAuth->getNameId();
        }
        $loginAttributes->setUserIdentifier($username);

        return new SelfValidatingPassport(
            new UserBadge($loginAttributes->getUserIdentifier(), function () use ($loginAttributes): User {
                return $this->samlProvider->findUser($loginAttributes);
            }),
            [new RememberMeBadge(), new SamlBadge($loginAttributes)]
        );
    }

    /**
     * Remembers the IDs of the processed response and assertion until they expire, so they can be used only once.
     *
     * @see https://github.com/SAML-Toolkits/php-saml#avoiding-replay-attacks
     */
    private function isReplayedResponse(Auth $oneLoginAuth): bool
    {
        $ids = array_filter(
            [$oneLoginAuth->getLastMessageId(), $oneLoginAuth->getLastAssertionId()],
            static fn (mixed $id): bool => \is_string($id) && $id !== ''
        );

        if (\count($ids) === 0) {
            $this->logger->critical('SAML login failed: response has neither a message nor an assertion ID');

            return true;
        }

        $notOnOrAfter = $oneLoginAuth->getLastAssertionNotOnOrAfter();
        if (\is_int($notOnOrAfter)) {
            $expiresAt = $notOnOrAfter + Constants::ALLOWED_CLOCK_DRIFT;
        } else {
            $expiresAt = time() + self::REPLAY_FALLBACK_LIFETIME;
        }
        // never store for less than a minute, to be safe against clock issues
        $expiresAt = max($expiresAt, time() + 60);

        $replayed = false;
        foreach ($ids as $id) {
            $isNew = false;
            // get() is locked, so concurrent requests with the same ID cannot both be accepted
            $this->cache->get('saml_' . hash('sha256', $id), static function (ItemInterface $item) use (&$isNew, $expiresAt): bool {
                $isNew = true;
                $item->expiresAt(new \DateTimeImmutable('@' . $expiresAt));

                return true;
            }, 0);

            if (!$isNew) {
                $replayed = true;
            }
        }

        return $replayed;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return $this->successHandler->onAuthenticationSuccess($request, $token);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->failureHandler->onAuthenticationFailure($request, $exception);
    }
}
