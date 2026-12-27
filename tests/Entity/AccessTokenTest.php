<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Entity;

use App\Entity\AccessToken;
use App\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(AccessToken::class)]
class AccessTokenTest extends AbstractEntityTestCase
{
    public function testDefaultValues(): void
    {
        $user = new User();
        $sut = new AccessToken($user, 'foo');

        self::assertNull($sut->getId());
        self::assertNull($sut->getName());
        self::assertNull($sut->getExpiresAt());
        self::assertNull($sut->getLastUsage());
        self::assertSame(hash('sha256', 'foo'), $sut->getTokenHash());
        self::assertSame('foo', $sut->getPlainToken());
        self::assertSame($user, $sut->getUser());
        self::assertTrue($sut->isValid());

        $sut->setName('bar');
        self::assertSame('bar', $sut->getName());

        $dateTime = new \DateTimeImmutable('-1 year');
        $sut->setLastUsage($dateTime);
        self::assertSame($dateTime, $sut->getLastUsage());

        $dateTime = new \DateTimeImmutable('-1 month');
        $sut->setExpiresAt($dateTime);
        self::assertSame($dateTime, $sut->getExpiresAt());
    }

    public function testGenerateToken(): void
    {
        $token = AccessToken::generateToken();
        self::assertStringStartsWith(AccessToken::TOKEN_PREFIX, $token);
        self::assertSame(31, \strlen($token));
        self::assertMatchesRegularExpression('/^kimai_[0-9a-f]{25}$/', $token);
        self::assertNotSame($token, AccessToken::generateToken());
    }

    public function testHashToken(): void
    {
        self::assertSame(hash('sha256', 'kimai_foo'), AccessToken::hashToken('kimai_foo'));
        self::assertSame(64, \strlen(AccessToken::hashToken('kimai_foo')));
        self::assertNotSame(AccessToken::hashToken('kimai_foo'), AccessToken::hashToken('kimai_bar'));
    }

    public function testIsValid(): void
    {
        $user = new User();
        $sut = new AccessToken($user, 'foo');
        $sut->setExpiresAt(new \DateTimeImmutable('-1 day'));
        self::assertFalse($sut->isValid());
    }

    public function testClone(): void
    {
        $user = new User();
        $sut = new AccessToken($user, 'foo');
        $this->assertCloneResetsId($sut);
    }
}
