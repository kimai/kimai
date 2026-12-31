<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Entity;

use App\Entity\Customer;
use App\Entity\CustomerRate;
use App\Entity\Rate;
use App\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

#[CoversTrait(Rate::class)]
#[CoversClass(CustomerRate::class)]
class CustomerRateTest extends TestCase
{
    public function testDefaultValues(): void
    {
        $sut = new CustomerRate();
        self::assertNull($sut->getId());
        self::assertSame(0.00, $sut->getRate());
        self::assertNull($sut->getInternalRate());
        self::assertNull($sut->getCustomer());
        self::assertNull($sut->getUser());
        self::assertSame(1, $sut->getScore());
        self::assertFalse($sut->isFixed());
    }

    public function testSetterAndGetter(): void
    {
        $sut = new CustomerRate();

        self::assertInstanceOf(CustomerRate::class, $sut->setIsFixed(true));
        self::assertTrue($sut->isFixed());

        self::assertInstanceOf(CustomerRate::class, $sut->setRate(12.34));
        self::assertSame(12.34, $sut->getRate());

        self::assertInstanceOf(CustomerRate::class, $sut->setInternalRate(7.12));
        self::assertSame(7.12, $sut->getInternalRate());
        $sut->setInternalRate(null);
        self::assertNull($sut->getInternalRate());

        $user = new User();
        $user->setAlias('foo');
        $user->setUserIdentifier('bar');
        self::assertInstanceOf(CustomerRate::class, $sut->setUser($user));
        self::assertSame($user, $sut->getUser());
        $sut->setUser(null);
        self::assertNull($sut->getUser());

        $entity = new Customer('foo');
        self::assertInstanceOf(CustomerRate::class, $sut->setCustomer($entity));
        self::assertSame($entity, $sut->getCustomer());
    }
}
