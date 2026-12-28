<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\WorkingTime\Mode;

use App\Entity\User;
use App\WorkingTime\Calculator\WorkingTimeCalculatorNone;
use App\WorkingTime\Mode\WorkingTimeModeNone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkingTimeModeNone::class)]
class WorkingTimeModeNoneTest extends TestCase
{
    public function testDefaults(): void
    {
        $sut = new WorkingTimeModeNone();
        self::assertSame('none', $sut->getId());
        self::assertSame(0, $sut->getOrder());
        self::assertSame('', $sut->getName());
        self::assertInstanceOf(WorkingTimeCalculatorNone::class, $sut->getCalculator(new User()));
    }
}
