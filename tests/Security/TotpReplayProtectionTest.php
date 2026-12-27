<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Security;

use App\Entity\User;
use App\Form\Model\TotpActivation;
use App\Security\TotpReplayProtection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

#[CoversClass(TotpReplayProtection::class)]
class TotpReplayProtectionTest extends TestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXP';

    private function createUser(string $username = 'foo'): User
    {
        $user = new User();
        $user->setUserIdentifier($username);
        $user->setTotpSecret(self::SECRET);
        $user->enableTotpAuthentication();

        return $user;
    }

    private function createSut(bool $isValid = true, ?CacheInterface $cache = null, ?LoggerInterface $logger = null): TotpReplayProtection
    {
        $inner = $this->createMock(TotpAuthenticatorInterface::class);
        $inner->method('checkCode')->willReturn($isValid);
        $inner->method('getQRContent')->willReturn('otpauth://totp/foo');
        $inner->method('generateSecret')->willReturn('ABCDEFGH');

        return new TotpReplayProtection($inner, $cache ?? new ArrayAdapter(), $logger ?? $this->createMock(LoggerInterface::class), 29);
    }

    public function testValidCodeIsAcceptedOnlyOnce(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('TOTP login failed: code was already used');

        $sut = $this->createSut(logger: $logger);
        $user = $this->createUser();

        self::assertTrue($sut->checkCode($user, '123456'));
        self::assertFalse($sut->checkCode($user, '123456'));
    }

    public function testWhitespaceIsIgnored(): void
    {
        $sut = $this->createSut();
        $user = $this->createUser();

        self::assertTrue($sut->checkCode($user, '123456'));
        self::assertFalse($sut->checkCode($user, ' 123 456 '));
    }

    public function testDifferentCodesAreAccepted(): void
    {
        $sut = $this->createSut();
        $user = $this->createUser();

        self::assertTrue($sut->checkCode($user, '123456'));
        self::assertTrue($sut->checkCode($user, '654321'));
    }

    public function testSameCodeOfDifferentUsersIsAccepted(): void
    {
        $sut = $this->createSut();

        self::assertTrue($sut->checkCode($this->createUser('foo'), '123456'));
        self::assertTrue($sut->checkCode($this->createUser('bar'), '123456'));
    }

    public function testInvalidCodeIsNotRemembered(): void
    {
        $cache = new ArrayAdapter();
        $user = $this->createUser();

        $sut = $this->createSut(false, $cache);
        self::assertFalse($sut->checkCode($user, '123456'));
        self::assertFalse($sut->checkCode($user, '123456'));

        // the code becomes valid (e.g. the user fixed the clock of the device): it must not be blocked
        $sut = $this->createSut(true, $cache);
        self::assertTrue($sut->checkCode($user, '123456'));
    }

    /**
     * The code of the activation form and of the following login are the same, as they are generated
     * from the same secret: they are only accepted once.
     */
    public function testActivationCodeCannotBeReusedForLogin(): void
    {
        $sut = $this->createSut();
        $user = $this->createUser();

        self::assertTrue($sut->checkCode(new TotpActivation($user, self::SECRET), '123456'));
        self::assertFalse($sut->checkCode($user, '123456'));
    }

    public function testCodeIsRememberedUntilItExpires(): void
    {
        $this->assertCacheLifetime($this->createUser(), 118);
    }

    public function testFallbackPeriodWithoutTotpConfiguration(): void
    {
        $user = $this->createMock(TwoFactorInterface::class);
        $user->method('getTotpAuthenticationUsername')->willReturn('foo');
        $user->method('getTotpAuthenticationConfiguration')->willReturn(null);

        $this->assertCacheLifetime($user, 118);
    }

    private function assertCacheLifetime(TwoFactorInterface $user, int $expected): void
    {
        $item = $this->createMock(ItemInterface::class);
        // period (30) + leeway before and after (2 * 29) + clock drift (30)
        $item->expects($this->once())->method('expiresAfter')->with($expected)->willReturnSelf();

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())->method('get')->willReturnCallback(
            static fn (string $key, callable $callback): mixed => $callback($item)
        );

        $sut = $this->createSut(cache: $cache);
        self::assertTrue($sut->checkCode($user, '123456'));
    }

    public function testDelegatesToDecoratedAuthenticator(): void
    {
        $sut = $this->createSut();

        self::assertSame('otpauth://totp/foo', $sut->getQRContent($this->createUser()));
        self::assertSame('ABCDEFGH', $sut->generateSecret());
    }
}
