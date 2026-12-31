<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Saml;

use App\Configuration\SamlConfigurationInterface;
use App\Entity\User;
use App\Saml\SamlAuthenticator;
use App\Saml\SamlAuthFactory;
use App\Saml\SamlBadge;
use App\Saml\SamlLoginAttributes;
use App\Saml\SamlProvider;
use App\Saml\SamlRequestStorage;
use App\Saml\Security\SamlAuthenticationFailureHandler;
use App\Saml\Security\SamlAuthenticationSuccessHandler;
use App\User\ExternalUserSanitizer;
use App\User\UserService;
use OneLogin\Saml2\Auth;
use OneLogin\Saml2\Constants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class TestSamlConfiguration implements SamlConfigurationInterface
{
    public function __construct(
        private readonly bool $activated = true,
        private readonly ?string $usernameAttribute = null,
        private readonly bool $rejectUnrequested = false,
        private readonly bool $rememberMe = true,
    ) {
    }

    public function isActivated(): bool
    {
        return $this->activated;
    }

    public function getTitle(): string
    {
        return 'SAML';
    }

    public function getProvider(): string
    {
        return 'provider';
    }

    public function getAttributeMapping(): array
    {
        return [];
    }

    public function getRolesAttribute(): ?string
    {
        return null;
    }

    public function getRolesMapping(): array
    {
        return [];
    }

    public function isRolesResetOnLogin(): bool
    {
        return false;
    }

    public function getConnection(): array
    {
        return ['security' => ['rejectUnsolicitedResponsesWithInResponseTo' => $this->rejectUnrequested]];
    }

    public function isRememberMe(): bool
    {
        return $this->rememberMe;
    }

    public function getUsernameAttribute(): ?string
    {
        return $this->usernameAttribute;
    }
}

#[CoversClass(SamlAuthenticator::class)]
class SamlAuthenticatorTest extends TestCase
{
    public function testSupportsReturnsFalseIfSamlIsDisabled(): void
    {
        $sut = $this->createSut($this->createConfiguration(false));

        self::assertFalse($sut->supports(Request::create('/saml_acs', 'POST')));
    }

    public function testSupportsReturnsFalseForNonPostRequests(): void
    {
        $sut = $this->createSut($this->createConfiguration());

        self::assertFalse($sut->supports(Request::create('/saml_acs', 'GET')));
    }

    public function testSupportsReturnsFalseForDifferentPath(): void
    {
        $sut = $this->createSut($this->createConfiguration());

        self::assertFalse($sut->supports(Request::create('/login', 'POST')));
    }

    public function testSupportsReturnsTrueForPostRequestOnCheckPath(): void
    {
        $sut = $this->createSut($this->createConfiguration());

        self::assertTrue($sut->supports(Request::create('/saml_acs', 'POST')));
    }

    public function testAuthenticateUsesNameIdAndBuildsPassport(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->once())->method('getAttributes')->willReturn([
            'mail' => ['foo@example.com'],
        ]);
        $this->stubResponseIds($auth);
        $auth->expects($this->once())->method('getSessionIndex')->willReturn('session-123');
        $auth->expects($this->once())->method('getNameId')->willReturn('name-id@example.com');
        $auth->expects($this->never())->method('getAttributesWithFriendlyName');

        $expectedUser = new User();
        $expectedUser->setUserIdentifier('name-id@example.com');

        $configuration = $this->createConfiguration();
        $provider = $this->createProviderForExistingUser($configuration, $expectedUser);

        $sut = $this->createSut(
            $configuration,
            $provider,
            authFactory: $this->createAuthFactory($auth)
        );

        $passport = $sut->authenticate(Request::create('/saml_acs', 'POST'));

        self::assertInstanceOf(SelfValidatingPassport::class, $passport);
        self::assertSame($expectedUser, $passport->getUser());

        $userBadge = $passport->getBadge(UserBadge::class);
        self::assertInstanceOf(UserBadge::class, $userBadge);
        self::assertSame('name-id@example.com', $userBadge->getUserIdentifier());

        self::assertTrue($passport->hasBadge(RememberMeBadge::class));

        $samlBadge = $passport->getBadge(SamlBadge::class);
        self::assertInstanceOf(SamlBadge::class, $samlBadge);
        self::assertSame([
            'mail' => ['foo@example.com'],
            'sessionIndex' => 'session-123',
        ], $samlBadge->getSamlLoginAttributes()->getAttributes());
    }

    public function testAuthenticateUsesFriendlyAttributeNamesAndConfiguredUsernameAttribute(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->never())->method('getAttributes');
        $auth->expects($this->once())->method('getAttributesWithFriendlyName')->willReturn([
            'uid' => ['friendly-user'],
            'mail' => ['friendly@example.com'],
        ]);
        $this->stubResponseIds($auth);
        $auth->expects($this->once())->method('getSessionIndex')->willReturn('friendly-session');
        $auth->expects($this->once())->method('getNameId')->willReturn('_transient-name-id');
        $auth->expects($this->once())->method('getNameIdFormat')->willReturn(Constants::NAMEID_TRANSIENT);

        $configuration = $this->createConfiguration(usernameAttribute: 'uid');
        $user = new User();
        $user->setUserIdentifier('friendly-user');
        $provider = $this->createProviderForExistingUser($configuration, $user);

        $sut = $this->createSut($configuration, $provider, authFactory: $this->createAuthFactory($auth));
        $this->setUseAttributeFriendlyName($sut, true);

        $passport = $sut->authenticate(Request::create('/saml_acs', 'POST'));

        self::assertSame('friendly-user', $passport->getUser()->getUserIdentifier());

        $samlBadge = $passport->getBadge(SamlBadge::class);
        self::assertInstanceOf(SamlBadge::class, $samlBadge);
        self::assertSame('friendly-user', $samlBadge->getSamlLoginAttributes()->getUserIdentifier());
        self::assertSame('_transient-name-id', $samlBadge->getSamlLoginAttributes()->getNameId());
        self::assertSame(Constants::NAMEID_TRANSIENT, $samlBadge->getSamlLoginAttributes()->getNameIdFormat());
    }

    public function testAuthenticateThrowsIfSamlResponseContainsErrors(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn(['invalid_response']);
        $auth->expects($this->exactly(2))->method('getLastErrorReason')->willReturn('Signature validation failed');

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('critical')
            ->with('SAML login failed: Signature validation failed');

        $sut = $this->createSut(
            $this->createConfiguration(),
            authFactory: $this->createAuthFactory($auth),
            logger: $logger
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Signature validation failed');

        $sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public function testAuthenticateRejectsReplayedResponse(): void
    {
        $cache = new ArrayAdapter();
        $configuration = $this->createConfiguration();

        $user = new User();
        $user->setUserIdentifier('name-id@example.com');

        $sut = $this->createSut(
            $configuration,
            $this->createProviderForExistingUser($configuration, $user),
            authFactory: $this->createAuthFactory($this->createValidAuth('response-1', 'assertion-1')),
            cache: $cache
        );
        $sut->authenticate(Request::create('/saml_acs', 'POST'))->getUser();

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('critical')
            ->with('SAML login failed: response was already used');

        $sut = $this->createSut(
            $configuration,
            authFactory: $this->createAuthFactory($this->createValidAuth('response-1', 'assertion-1', false)),
            logger: $logger,
            cache: $cache
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('SAML response was already used');

        $sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public function testAuthenticateRejectsReusedAssertionInNewResponse(): void
    {
        $cache = new ArrayAdapter();
        $configuration = $this->createConfiguration();

        $user = new User();
        $user->setUserIdentifier('name-id@example.com');

        $sut = $this->createSut(
            $configuration,
            $this->createProviderForExistingUser($configuration, $user),
            authFactory: $this->createAuthFactory($this->createValidAuth('response-1', 'assertion-1')),
            cache: $cache
        );
        $sut->authenticate(Request::create('/saml_acs', 'POST'))->getUser();

        $sut = $this->createSut(
            $configuration,
            authFactory: $this->createAuthFactory($this->createValidAuth('response-2', 'assertion-1', false)),
            cache: $cache
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('SAML response was already used');

        $sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public function testAuthenticateAcceptsDifferentResponses(): void
    {
        $cache = new ArrayAdapter();
        $configuration = $this->createConfiguration();

        foreach (['1', '2'] as $id) {
            $user = new User();
            $user->setUserIdentifier('name-id@example.com');

            $sut = $this->createSut(
                $configuration,
                $this->createProviderForExistingUser($configuration, $user),
                authFactory: $this->createAuthFactory($this->createValidAuth('response-' . $id, 'assertion-' . $id)),
                cache: $cache
            );

            self::assertSame($user, $sut->authenticate(Request::create('/saml_acs', 'POST'))->getUser());
        }
    }

    public function testAuthenticateRejectsResponseWithoutIds(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->once())->method('getLastMessageId')->willReturn(null);
        $auth->expects($this->once())->method('getLastAssertionId')->willReturn('');
        $auth->expects($this->never())->method('getNameId');

        $sut = $this->createSut(
            $this->createConfiguration(),
            authFactory: $this->createAuthFactory($auth),
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('SAML response was already used');

        $sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public function testReplayCacheExpiresAfterNotOnOrAfterAndClockDrift(): void
    {
        $notOnOrAfter = time() + 300;
        $expected = $notOnOrAfter + Constants::ALLOWED_CLOCK_DRIFT;

        self::assertSame([$expected, $expected], $this->collectReplayCacheExpiries($notOnOrAfter));
    }

    public function testReplayCacheUsesFallbackLifetimeWithoutNotOnOrAfter(): void
    {
        $before = time();
        $expiries = $this->collectReplayCacheExpiries(null);

        self::assertCount(2, $expiries);
        foreach ($expiries as $expiry) {
            self::assertGreaterThanOrEqual($before + 86400, $expiry);
            self::assertLessThanOrEqual(time() + 86400, $expiry);
        }
    }

    public function testReplayCacheStoresExpiredAssertionsForAtLeastOneMinute(): void
    {
        $before = time();
        $expiries = $this->collectReplayCacheExpiries($before - 3600);

        self::assertCount(2, $expiries);
        foreach ($expiries as $expiry) {
            self::assertGreaterThanOrEqual($before + 60, $expiry);
        }
    }

    public function testAuthenticateThrowsIfConfiguredUsernameAttributeIsMissing(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->once())->method('getAttributes')->willReturn([
            'mail' => ['foo@example.com'],
        ]);
        $this->stubResponseIds($auth);
        $auth->expects($this->once())->method('getSessionIndex')->willReturn('missing-session');
        $auth->expects($this->never())->method('getNameId');

        $configuration = $this->createConfiguration(usernameAttribute: 'uid');

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('critical')
            ->with("Attribute 'uid' not found in SAML data");

        $sut = $this->createSut(
            $configuration,
            authFactory: $this->createAuthFactory($auth),
            logger: $logger
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage("Attribute 'uid' not found in SAML data");

        $sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public function testCreateTokenCopiesUserRolesAndSamlAttributes(): void
    {
        $user = new User();
        $user->setUserIdentifier('saml-user');
        $user->setRoles(['ROLE_USER', 'ROLE_TEAMLEAD']);

        $loginAttributes = new SamlLoginAttributes();
        $loginAttributes->setAttributes([
            'mail' => ['foo@example.com'],
            'sessionIndex' => 'token-session',
        ]);

        $passport = new SelfValidatingPassport(
            new UserBadge('saml-user', static fn (): User => $user),
            [new SamlBadge($loginAttributes)]
        );

        $sut = $this->createSut($this->createConfiguration());
        $token = $sut->createToken($passport, 'secured_area');

        self::assertSame($user, $token->getUser());
        self::assertSame('saml-user', $token->getUserIdentifier());
        self::assertEqualsCanonicalizing(['ROLE_USER', 'ROLE_TEAMLEAD'], $token->getRoleNames());
        self::assertSame([
            'mail' => ['foo@example.com'],
            'sessionIndex' => 'token-session',
        ], $token->getAttributes());
    }

    public function testCreateTokenStoresNameIdForLogout(): void
    {
        $user = new User();
        $user->setUserIdentifier('saml-user');

        $loginAttributes = new SamlLoginAttributes();
        $loginAttributes->setAttributes(['sessionIndex' => 'token-session']);
        $loginAttributes->setNameId('_transient-name-id', Constants::NAMEID_TRANSIENT);

        $passport = new SelfValidatingPassport(
            new UserBadge('saml-user', static fn (): User => $user),
            [new SamlBadge($loginAttributes)]
        );

        $token = $this->createSut($this->createConfiguration())->createToken($passport, 'secured_area');

        self::assertSame([
            'sessionIndex' => 'token-session',
            'nameId' => '_transient-name-id',
            'nameIdFormat' => Constants::NAMEID_TRANSIENT,
        ], $token->getAttributes());
    }

    public function testAuthenticationSuccessDelegatesToSuccessHandler(): void
    {
        $user = new User();
        $user->setUserIdentifier('success-user');
        $token = $this->createTokenForUser($user);
        $request = Request::create('/saml_acs', 'POST');
        $successHandler = $this->createSuccessHandler(['homepage' => '/dashboard']);

        $sut = $this->createSut($this->createConfiguration(), successHandler: $successHandler);

        $response = $sut->onAuthenticationSuccess($request, $token, 'secured_area');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/dashboard', $response->getTargetUrl());
    }

    public function testAuthenticationFailureDelegatesToFailureHandler(): void
    {
        $request = Request::create('/saml_acs', 'POST');
        $request->attributes->set('_stateless', true);
        $exception = new AuthenticationException('failure');
        $failureHandler = $this->createFailureHandler(['login' => '/login']);

        $sut = $this->createSut($this->createConfiguration(), failureHandler: $failureHandler);
        $response = $sut->onAuthenticationFailure($request, $exception);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/login', $response->getTargetUrl());
    }

    public function testAuthenticateAcceptsResponseForLoginOfThisBrowser(): void
    {
        $configuration = $this->createConfiguration(rejectUnrequested: true);
        $user = new User();
        $user->setUserIdentifier('name-id@example.com');

        $auth = $this->createValidAuth('response-1', 'assertion-1');
        $auth->method('getLastResponseXML')->willReturn($this->createResponseXml('ONELOGIN_2', 'ONELOGIN_2'));

        $sut = $this->createSut(
            $configuration,
            $this->createProviderForExistingUser($configuration, $user),
            successHandler: $this->createSuccessHandler(['homepage' => '/dashboard']),
            authFactory: $this->createAuthFactory($auth)
        );

        $request = Request::create('/saml_acs', 'POST');
        $request->cookies->set(SamlRequestStorage::COOKIE_NAME, 'ONELOGIN_1,ONELOGIN_2');

        $passport = $sut->authenticate($request);
        self::assertSame($user, $passport->getUser());

        // the answered login is removed, a login in another browser tab is still pending
        $response = $sut->onAuthenticationSuccess($request, $sut->createToken($passport, 'secured_area'), 'secured_area');
        self::assertNotNull($response);
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame(SamlRequestStorage::COOKIE_NAME, $cookies[0]->getName());
        self::assertSame('ONELOGIN_1', $cookies[0]->getValue());
    }

    public static function getUnrequestedResponses(): iterable
    {
        yield 'login of another browser' => ['ONELOGIN_9', 'ONELOGIN_9', 'ONELOGIN_1'];
        yield 'no pending login' => ['ONELOGIN_9', 'ONELOGIN_9', null];
        yield 'message and assertion name different logins' => ['ONELOGIN_1', 'ONELOGIN_9', 'ONELOGIN_1'];
        // the message is not signed if the identity provider only signs the assertion
        yield 'attribute was removed from the message' => [null, 'ONELOGIN_9', 'ONELOGIN_1'];
        yield 'attribute is only part of the message' => ['ONELOGIN_9', null, 'ONELOGIN_1'];
    }

    #[DataProvider('getUnrequestedResponses')]
    public function testAuthenticateRejectsResponseForLoginOfAnotherBrowser(?string $message, ?string $assertion, ?string $cookie): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->once())->method('getLastResponseXML')->willReturn($this->createResponseXml($message, $assertion));
        // the response is not marked as used, the browser which started the login can still use it
        $auth->expects($this->never())->method('getLastMessageId');
        $auth->expects($this->never())->method('getLastAssertionId');
        $auth->expects($this->never())->method('getAttributes');

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('critical')
            ->with('SAML login failed: response answers a login that was not started in this browser');

        $sut = $this->createSut(
            $this->createConfiguration(rejectUnrequested: true),
            authFactory: $this->createAuthFactory($auth),
            logger: $logger
        );

        $request = Request::create('/saml_acs', 'POST');
        if ($cookie !== null) {
            $request->cookies->set(SamlRequestStorage::COOKIE_NAME, $cookie);
        }

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('SAML response answers a login that was not started in this browser');

        $sut->authenticate($request);
    }

    public function testAuthenticateRejectsUnreadableResponseIfUnrequestedResponsesAreRejected(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->once())->method('getLastResponseXML')->willReturn('<samlp:Response');
        $auth->expects($this->never())->method('getAttributes');

        $sut = $this->createSut($this->createConfiguration(rejectUnrequested: true), authFactory: $this->createAuthFactory($auth));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('SAML response answers a login that was not started in this browser');

        @$sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public function testAuthenticateAcceptsResponseForLoginOfAnotherBrowserByDefault(): void
    {
        $configuration = $this->createConfiguration();
        $user = new User();
        $user->setUserIdentifier('name-id@example.com');

        $auth = $this->createValidAuth('response-1', 'assertion-1');
        $auth->method('getLastResponseXML')->willReturn($this->createResponseXml('ONELOGIN_9', 'ONELOGIN_9'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('critical');
        $logger->expects($this->once())->method('info')->with('SAML response answers a login that was not started in this browser');

        $sut = $this->createSut(
            $configuration,
            $this->createProviderForExistingUser($configuration, $user),
            authFactory: $this->createAuthFactory($auth),
            logger: $logger
        );

        $request = Request::create('/saml_acs', 'POST');
        $passport = $sut->authenticate($request);
        self::assertSame($user, $passport->getUser());

        $response = $sut->onAuthenticationSuccess($request, $sut->createToken($passport, 'secured_area'), 'secured_area');
        self::assertNotNull($response);
        self::assertCount(0, $response->headers->getCookies());
    }

    public function testAuthenticateAcceptsLoginThatWasStartedAtIdentityProvider(): void
    {
        $configuration = $this->createConfiguration(rejectUnrequested: true);
        $user = new User();
        $user->setUserIdentifier('name-id@example.com');

        $auth = $this->createValidAuth('response-1', 'assertion-1');
        $auth->method('getLastResponseXML')->willReturn($this->createResponseXml(null, null));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('critical');
        $logger->expects($this->never())->method('info');

        $sut = $this->createSut(
            $configuration,
            $this->createProviderForExistingUser($configuration, $user),
            authFactory: $this->createAuthFactory($auth),
            logger: $logger
        );

        $request = Request::create('/saml_acs', 'POST');
        $request->cookies->set(SamlRequestStorage::COOKIE_NAME, 'ONELOGIN_1');

        self::assertSame($user, $sut->authenticate($request)->getUser());
    }

    public function testAuthenticateThrowsIfResponseCannotBeProcessed(): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse')->willThrowException(new \ValueError('DOMDocument::loadXML(): Argument #1 ($source) must not be empty'));
        $auth->expects($this->never())->method('getErrors');

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with('SAML login failed: DOMDocument::loadXML(): Argument #1 ($source) must not be empty');

        $sut = $this->createSut($this->createConfiguration(), authFactory: $this->createAuthFactory($auth), logger: $logger);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid SAML response');

        $sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public static function getMissingUserIdentifiers(): iterable
    {
        yield 'no NameID' => [null, null, []];
        yield 'empty NameID' => [null, '', []];
        yield 'blank NameID' => [null, ' ', []];
        yield 'attribute without value' => ['uid', 'name-id@example.com', ['uid' => []]];
        yield 'attribute with empty value' => ['uid', 'name-id@example.com', ['uid' => ['']]];
        yield 'attribute is not a list' => ['uid', 'name-id@example.com', ['uid' => 'friendly-user']];
    }

    #[DataProvider('getMissingUserIdentifiers')]
    public function testAuthenticateThrowsWithoutUserIdentifier(?string $usernameAttribute, ?string $nameId, array $attributes): void
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->once())->method('getAttributes')->willReturn($attributes);
        $this->stubResponseIds($auth);
        $auth->expects($this->once())->method('getNameId')->willReturn($nameId);

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('critical')
            ->with('SAML login failed: response contains no user identifier');

        $sut = $this->createSut(
            $this->createConfiguration(usernameAttribute: $usernameAttribute),
            authFactory: $this->createAuthFactory($auth),
            logger: $logger
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('SAML response contains no user identifier');

        $sut->authenticate(Request::create('/saml_acs', 'POST'));
    }

    public function testAuthenticateDoesNotRememberUserIfDeactivated(): void
    {
        $configuration = $this->createConfiguration(rememberMe: false);
        $user = new User();
        $user->setUserIdentifier('name-id@example.com');

        $sut = $this->createSut(
            $configuration,
            $this->createProviderForExistingUser($configuration, $user),
            authFactory: $this->createAuthFactory($this->createValidAuth('response-1', 'assertion-1'))
        );

        $passport = $sut->authenticate(Request::create('/saml_acs', 'POST'));

        self::assertSame($user, $passport->getUser());
        self::assertFalse($passport->hasBadge(RememberMeBadge::class));
        self::assertTrue($passport->hasBadge(SamlBadge::class));
    }

    private function createResponseXml(?string $messageInResponseTo, ?string $assertionInResponseTo): string
    {
        $message = $messageInResponseTo !== null ? ' InResponseTo="' . $messageInResponseTo . '"' : '';
        $assertion = $assertionInResponseTo !== null ? ' InResponseTo="' . $assertionInResponseTo . '"' : '';

        return <<<XML
            <samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="response-1" Version="2.0"{$message}>
                <saml:Issuer>https://idp.example.com/metadata</saml:Issuer>
                <saml:Assertion ID="assertion-1" Version="2.0">
                    <saml:Subject>
                        <saml:NameID>name-id@example.com</saml:NameID>
                        <saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">
                            <saml:SubjectConfirmationData Recipient="https://kimai.example.com/auth/saml/acs"{$assertion}/>
                        </saml:SubjectConfirmation>
                    </saml:Subject>
                </saml:Assertion>
            </samlp:Response>
            XML;
    }

    private function createSut(
        TestSamlConfiguration $configuration,
        ?SamlProvider $provider = null,
        ?SamlAuthenticationSuccessHandler $successHandler = null,
        ?SamlAuthenticationFailureHandler $failureHandler = null,
        ?SamlAuthFactory $authFactory = null,
        ?LoggerInterface $logger = null,
        ?CacheInterface $cache = null,
    ): SamlAuthenticator {
        return new SamlAuthenticator(
            new HttpUtils($this->createUrlGenerator(), $this->createUrlMatcher()),
            $successHandler ?? $this->createSuccessHandler(),
            $failureHandler ?? $this->createFailureHandler(),
            $authFactory ?? $this->createMock(SamlAuthFactory::class),
            $provider ?? $this->createUnusedProvider($configuration),
            $configuration,
            $logger ?? $this->createMock(LoggerInterface::class),
            $cache ?? new ArrayAdapter(),
            new SamlRequestStorage()
        );
    }

    private function stubResponseIds(Auth&MockObject $auth, string $messageId = 'response-id', string $assertionId = 'assertion-id', ?int $notOnOrAfter = null): void
    {
        $auth->expects($this->once())->method('getLastMessageId')->willReturn($messageId);
        $auth->expects($this->once())->method('getLastAssertionId')->willReturn($assertionId);
        $auth->expects($this->once())->method('getLastAssertionNotOnOrAfter')->willReturn($notOnOrAfter ?? time() + 300);
    }

    private function createValidAuth(string $messageId, string $assertionId, bool $accepted = true): Auth&MockObject
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $this->stubResponseIds($auth, $messageId, $assertionId);
        $auth->expects($accepted ? $this->once() : $this->never())->method('getAttributes')->willReturn([]);
        $auth->expects($accepted ? $this->once() : $this->never())->method('getNameId')->willReturn('name-id@example.com');

        return $auth;
    }

    /**
     * @return array<int>
     */
    private function collectReplayCacheExpiries(?int $notOnOrAfter): array
    {
        $auth = $this->createMock(Auth::class);
        $auth->expects($this->once())->method('processResponse');
        $auth->expects($this->once())->method('getErrors')->willReturn([]);
        $auth->expects($this->once())->method('getLastMessageId')->willReturn('response-id');
        $auth->expects($this->once())->method('getLastAssertionId')->willReturn('assertion-id');
        $auth->expects($this->once())->method('getLastAssertionNotOnOrAfter')->willReturn($notOnOrAfter);
        $auth->expects($this->once())->method('getAttributes')->willReturn([]);
        $auth->expects($this->once())->method('getNameId')->willReturn('name-id@example.com');

        $expiries = [];
        $keys = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache
            ->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(function (string $key, callable $callback) use (&$expiries, &$keys): mixed {
                $keys[] = $key;
                $item = $this->createMock(ItemInterface::class);
                $item
                    ->expects($this->once())
                    ->method('expiresAt')
                    ->willReturnCallback(function (?\DateTimeInterface $expiration) use (&$expiries, $item): ItemInterface {
                        self::assertNotNull($expiration);
                        $expiries[] = $expiration->getTimestamp();

                        return $item;
                    });

                return $callback($item);
            });

        $sut = $this->createSut($this->createConfiguration(), authFactory: $this->createAuthFactory($auth), cache: $cache);
        $sut->authenticate(Request::create('/saml_acs', 'POST'));

        self::assertSame(['saml_' . hash('sha256', 'response-id'), 'saml_' . hash('sha256', 'assertion-id')], $keys);

        return $expiries;
    }

    private function createConfiguration(bool $activated = true, ?string $usernameAttribute = null, bool $rejectUnrequested = false, bool $rememberMe = true): TestSamlConfiguration
    {
        return new TestSamlConfiguration($activated, $usernameAttribute, $rejectUnrequested, $rememberMe);
    }

    private function createAuthFactory(Auth $auth): SamlAuthFactory
    {
        $factory = $this->createMock(SamlAuthFactory::class);
        $factory->expects($this->once())->method('create')->willReturn($auth);

        return $factory;
    }

    private function createProviderForExistingUser(TestSamlConfiguration $configuration, User $user): SamlProvider
    {
        /** @var UserProviderInterface<User>&MockObject $userProvider */
        $userProvider = $this->getMockBuilder(UserProviderInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['refreshUser', 'supportsClass', 'loadUserByIdentifier'])
            ->getMock();
        $userProvider
            ->expects($this->once())
            ->method('loadUserByIdentifier')
            ->with($user->getUserIdentifier())
            ->willReturn($user);

        $userService = $this->createMock(UserService::class);
        $userService->expects($this->once())->method('saveUser')->with($user);
        $userService->expects($this->never())->method('createNewUser');

        return new SamlProvider($userService, $userProvider, $configuration, $this->createUserSanitizer(), $this->createMock(LoggerInterface::class));
    }

    private function createUserSanitizer(): ExternalUserSanitizer
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        return new ExternalUserSanitizer($validator, $this->createMock(LoggerInterface::class));
    }

    private function createUnusedProvider(TestSamlConfiguration $configuration): SamlProvider
    {
        /** @var UserProviderInterface<User>&MockObject $userProvider */
        $userProvider = $this->getMockBuilder(UserProviderInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['refreshUser', 'supportsClass', 'loadUserByIdentifier'])
            ->getMock();
        $userProvider->expects($this->never())->method('loadUserByIdentifier');

        $userService = $this->createMock(UserService::class);
        $userService->expects($this->never())->method('createNewUser');
        $userService->expects($this->never())->method('saveUser');

        return new SamlProvider($userService, $userProvider, $configuration, $this->createUserSanitizer(), $this->createMock(LoggerInterface::class));
    }

    private function createTokenForUser(User $user): TokenInterface
    {
        $passport = new SelfValidatingPassport(new UserBadge($user->getUserIdentifier(), static fn () => $user));

        return $this->createSut($this->createConfiguration())->createToken($passport, 'secured_area');
    }

    private function setUseAttributeFriendlyName(SamlAuthenticator $authenticator, bool $value): void
    {
        $property = new \ReflectionProperty($authenticator, 'options');
        $options = $property->getValue($authenticator);
        if (!\is_array($options)) {
            throw new \RuntimeException('Expected authenticator options to be an array');
        }
        $options['use_attribute_friendly_name'] = $value;
        $property->setValue($authenticator, $options);
    }

    private function createSuccessHandler(array $rules = []): SamlAuthenticationSuccessHandler
    {
        return new SamlAuthenticationSuccessHandler(new HttpUtils($this->createUrlGenerator($rules)));
    }

    private function createFailureHandler(array $rules = []): SamlAuthenticationFailureHandler
    {
        return new SamlAuthenticationFailureHandler(
            $this->createMock(HttpKernelInterface::class),
            new HttpUtils($this->createUrlGenerator($rules))
        );
    }

    /**
     * @param array<string, string> $rules
     */
    private function createUrlGenerator(array $rules = []): UrlGeneratorInterface
    {
        $urlGenerator = $this->getMockBuilder(UrlGeneratorInterface::class)->getMock();
        $urlGenerator
            ->expects($this->any())
            ->method('generate')
            ->willReturnCallback(static function ($name) use ($rules): string {
                if (\array_key_exists((string) $name, $rules)) {
                    return $rules[(string) $name];
                }

                return (string) $name;
            })
        ;

        return $urlGenerator;
    }

    /**
     * @return UrlMatcherInterface&MockObject
     */
    private function createUrlMatcher(): UrlMatcherInterface
    {
        $matcher = $this->getMockBuilder(UrlMatcherInterface::class)->getMock();
        $matcher
            ->expects($this->any())
            ->method('match')
            ->willReturnCallback(static function (string $pathInfo): array {
                return ['_route' => ltrim($pathInfo, '/')];
            })
        ;

        return $matcher;
    }
}
