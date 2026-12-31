<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

use App\Configuration\SamlConfigurationInterface;
use App\Saml\Security\SamlAuthenticationFailureHandler;
use App\Saml\Security\SamlAuthenticationSuccessHandler;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use OneLogin\Saml2\Utils;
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
    /**
     * Request attribute with the IDs of the logins, which were answered by the processed response.
     */
    private const ANSWERED_REQUESTS = '_saml_answered_requests';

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
        private readonly SamlRequestStorage $requestStorage,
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
                $loginAttributes = $badge->getSamlLoginAttributes();
                $token->setAttributes($loginAttributes->getAttributes());
                // required for the logout at the identity provider, the user identifier can be a different value
                if ($loginAttributes->getNameId() !== null) {
                    $token->setAttribute('nameId', $loginAttributes->getNameId());
                    $token->setAttribute('nameIdFormat', $loginAttributes->getNameIdFormat());
                }
            }
        }

        return $token;
    }

    public function authenticate(Request $request): Passport
    {
        $oneLoginAuth = $this->samlAuthFactory->create();

        try {
            $oneLoginAuth->processResponse();
        } catch (\Throwable $ex) {
            // a request without a SAML response, or one that cannot be decoded or parsed
            $this->logger->warning('SAML login failed: ' . $ex->getMessage());
            throw new AuthenticationException('Invalid SAML response');
        }

        // file_put_contents(__DIR__ . '/../../var/log/saml.xml', $oneLoginAuth->getLastResponseXML());

        if (\count($oneLoginAuth->getErrors()) > 0) {
            $this->logger->critical('SAML login failed: ' . $oneLoginAuth->getLastErrorReason());
            throw new AuthenticationException($oneLoginAuth->getLastErrorReason());
        }

        if ($this->isUnrequestedResponse($request, $oneLoginAuth)) {
            if ($this->isRejectingUnrequestedResponses()) {
                $this->logger->critical('SAML login failed: response answers a login that was not started in this browser');
                throw new AuthenticationException('SAML response answers a login that was not started in this browser');
            }
            $this->logger->info('SAML response answers a login that was not started in this browser');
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

            $username = \is_array($attributes[$usernameAttribute]) ? ($attributes[$usernameAttribute][0] ?? null) : null;
            $nameId = $oneLoginAuth->getNameId();
        } else {
            $username = $nameId = $oneLoginAuth->getNameId();
        }

        if (!\is_string($username) || trim($username) === '') {
            $this->logger->critical('SAML login failed: response contains no user identifier');
            throw new AuthenticationException('SAML response contains no user identifier');
        }
        $loginAttributes->setUserIdentifier($username);

        if (\is_string($nameId) && $nameId !== '') {
            $nameIdFormat = $oneLoginAuth->getNameIdFormat();
            $loginAttributes->setNameId($nameId, \is_string($nameIdFormat) && $nameIdFormat !== '' ? $nameIdFormat : null);
        }

        $badges = [];
        // TODO 3.0 remove method_exists()
        if (!method_exists($this->configuration, 'isRememberMe') || $this->configuration->isRememberMe()) {
            $badges[] = new RememberMeBadge();
        }
        $badges[] = new SamlBadge($loginAttributes);

        return new SelfValidatingPassport(
            new UserBadge($username, function () use ($loginAttributes) {
                return $this->samlProvider->findUser($loginAttributes);
            }),
            $badges
        );
    }

    /**
     * Whether the response answers a login, which was not started in this browser.
     * A login that was started at the identity provider has no request and is not checked here.
     */
    private function isUnrequestedResponse(Request $request, Auth $oneLoginAuth): bool
    {
        $inResponseTo = $this->getInResponseTo($oneLoginAuth);
        if ($inResponseTo === null) {
            return true;
        }

        if (\count($inResponseTo) === 0) {
            return false;
        }

        if (\count(array_diff($inResponseTo, $this->requestStorage->getRequestIds($request))) > 0) {
            return true;
        }

        $request->attributes->set(self::ANSWERED_REQUESTS, $inResponseTo);

        return false;
    }

    /**
     * Returns the IDs of the logins, which the validated response claims to answer.
     *
     * The message and the assertion are read, because only one of them might be signed: if the attribute
     * was removed from an unsigned message, the signed assertion still names the login.
     *
     * @return list<string>|null null if the response cannot be read
     */
    private function getInResponseTo(Auth $oneLoginAuth): ?array
    {
        $xml = $oneLoginAuth->getLastResponseXML();
        if (!\is_string($xml) || $xml === '') {
            return null;
        }

        try {
            $document = Utils::loadXML(new \DOMDocument(), $xml);
        } catch (\Exception) {
            return null;
        }

        if (!$document instanceof \DOMDocument) {
            return null;
        }

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('samlp', Constants::NS_SAMLP);
        $xpath->registerNamespace('saml', Constants::NS_SAML);

        $nodes = $xpath->query(
            '/samlp:Response/@InResponseTo'
            . ' | /samlp:Response/saml:Assertion/saml:Subject/saml:SubjectConfirmation/saml:SubjectConfirmationData/@InResponseTo'
        );
        if ($nodes === false) {
            return null;
        }

        $requestIds = [];
        foreach ($nodes as $node) {
            $requestId = trim((string) $node->nodeValue);
            if ($requestId !== '' && !\in_array($requestId, $requestIds, true)) {
                $requestIds[] = $requestId;
            }
        }

        return $requestIds;
    }

    private function isRejectingUnrequestedResponses(): bool
    {
        $connection = $this->configuration->getConnection();

        return isset($connection['security']) && \is_array($connection['security'])
            && (bool) ($connection['security']['rejectUnsolicitedResponsesWithInResponseTo'] ?? false);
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
        $response = $this->successHandler->onAuthenticationSuccess($request, $token);

        $answered = $request->attributes->get(self::ANSWERED_REQUESTS);
        if (\is_array($answered) && $response !== null) {
            $this->requestStorage->removeRequestIds($request, $response, array_filter($answered, '\is_string'));
        }

        return $response;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->failureHandler->onAuthenticationFailure($request, $exception);
    }
}
