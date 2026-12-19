<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\TwoFactorCondition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

#[CoversClass(TwoFactorCondition::class)]
class TwoFactorConditionTest extends TestCase
{
    private function createUser(string $username): User
    {
        $user = new User();
        $user->setUserIdentifier($username);
        $user->setPassword('foo');

        return $user;
    }

    private function createContext(User $user, string $uri = '/en/login_check', ?string $route = null): AuthenticationContextInterface
    {
        $request = Request::create($uri, 'POST');
        if ($route !== null) {
            $request->attributes->set('_route', $route);
        }

        $context = $this->createMock(AuthenticationContextInterface::class);
        $context->method('getUser')->willReturn($user);
        $context->method('getRequest')->willReturn($request);

        return $context;
    }

    private function createSut(?TokenInterface $currentToken): TwoFactorCondition
    {
        $storage = new TokenStorage();
        $storage->setToken($currentToken);

        return new TwoFactorCondition($storage);
    }

    public function testApiRequestsNeverRequireTwoFactor(): void
    {
        $sut = $this->createSut(null);
        $context = $this->createContext($this->createUser('victim'), '/api/timesheets');

        self::assertFalse($sut->shouldPerformTwoFactorAuthentication($context));
    }

    /**
     * The 2FA exception is deliberately not decoded: an encoded API URL must fail closed and require the TOTP code.
     * The API firewall is stateless and has no 2FA, so the condition is only consulted for logins in "secured_area".
     */
    public function testEncodedApiRequestsRequireTwoFactor(): void
    {
        $sut = $this->createSut(null);

        foreach (['/%61pi/timesheets', '/%61%70%69/timesheets', '/api%2Ftimesheets'] as $uri) {
            $context = $this->createContext($this->createUser('victim'), $uri);
            self::assertTrue($sut->shouldPerformTwoFactorAuthentication($context), $uri);
        }
    }

    public function testFreshLoginRequiresTwoFactor(): void
    {
        $sut = $this->createSut(null);
        $context = $this->createContext($this->createUser('victim'));

        self::assertTrue($sut->shouldPerformTwoFactorAuthentication($context));
    }

    public function testRememberedUserCanUnlockWithoutTwoFactor(): void
    {
        $user = $this->createUser('john');
        $sut = $this->createSut(new RememberMeToken($user, 'secured_area', 'secret'));
        $context = $this->createContext($user);

        self::assertFalse($sut->shouldPerformTwoFactorAuthentication($context));
    }

    public function testRememberedUserIsComparedByIdentifierNotByInstance(): void
    {
        $sut = $this->createSut(new RememberMeToken($this->createUser('john'), 'secured_area', 'secret'));
        // a different object instance for the same user (e.g. re-loaded from the database)
        $context = $this->createContext($this->createUser('john'));

        self::assertFalse($sut->shouldPerformTwoFactorAuthentication($context));
    }

    /**
     * Regression test: a remember-me cookie for one account must never skip the 2FA of another account.
     */
    public function testRememberedUserCannotSkipTwoFactorOfOtherUser(): void
    {
        $sut = $this->createSut(new RememberMeToken($this->createUser('attacker'), 'secured_area', 'secret'));
        $context = $this->createContext($this->createUser('victim'));

        self::assertTrue($sut->shouldPerformTwoFactorAuthentication($context));
    }

    /**
     * Regression test: an existing (fully authenticated) session must never skip the 2FA of another account.
     */
    public function testFullyAuthenticatedUserCannotSkipTwoFactorOfOtherUser(): void
    {
        $sut = $this->createSut(new PostAuthenticationToken($this->createUser('attacker'), 'secured_area', ['ROLE_USER']));
        $context = $this->createContext($this->createUser('victim'));

        self::assertTrue($sut->shouldPerformTwoFactorAuthentication($context));
    }

    /**
     * Only a remember-me token proves that the TOTP challenge was passed before.
     */
    public function testFullyAuthenticatedTokenOfSameUserStillRequiresTwoFactor(): void
    {
        $user = $this->createUser('john');
        $sut = $this->createSut(new UsernamePasswordToken($user, 'secured_area', ['ROLE_USER']));
        $context = $this->createContext($user);

        self::assertTrue($sut->shouldPerformTwoFactorAuthentication($context));
    }

    /**
     * A login link (e.g. from the password reset email) opened in a remembered session must not skip the 2FA.
     */
    public function testRememberedUserCannotSkipTwoFactorWithLoginLink(): void
    {
        $user = $this->createUser('john');
        $sut = $this->createSut(new RememberMeToken($user, 'secured_area', 'secret'));
        $context = $this->createContext($user, '/en/auth/link/check', 'link_login_check');

        self::assertTrue($sut->shouldPerformTwoFactorAuthentication($context));
    }
}
