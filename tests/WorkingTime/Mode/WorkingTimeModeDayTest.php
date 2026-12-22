<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\WorkingTime\Mode;

use App\Entity\User;
use App\WorkingTime\Calculator\WorkingTimeCalculatorDay;
use App\WorkingTime\Mode\WorkingTimeModeDay;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkingTimeModeDay::class)]
class WorkingTimeModeDayTest extends TestCase
{
    public function testDefaults(): void
    {
        $user = new User();
        $user->setWorkContractMode('day');
        $sut = new WorkingTimeModeDay();
        self::assertSame('day', $sut->getId());
        self::assertSame(10, $sut->getOrder());
        self::assertSame('hours_per_day', $sut->getName());
        self::assertInstanceOf(WorkingTimeCalculatorDay::class, $sut->getCalculator($user));
        $fields = $sut->getFormFields();
        self::assertCount(7, $fields);
    }
}
