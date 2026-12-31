<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Export\Annotation;

use App\Export\Annotation\Expose;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Expose::class)]
class ExposeTest extends TestCase
{
    public function testConstruct(): void
    {
        $sut = new Expose();

        self::assertNull($sut->name);
        self::assertNull($sut->label);
        self::assertSame('string', $sut->type);
        self::assertNull($sut->exp);
    }

    public function testWithValues(): void
    {
        $sut = new Expose('name', 'label', 'integer', 'obj.name === null ? 111 : obj.name');

        self::assertSame('name', $sut->name);
        self::assertSame('label', $sut->label);
        self::assertSame('integer', $sut->type);
        self::assertSame('obj.name === null ? 111 : obj.name', $sut->exp);
    }

    public function testUnknownWithValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Unknown type "number" on annotation "App\Export\Annotation\Expose".');

        $sut = new Expose('name', 'label', 'number', 'obj.name === null ? 111 : obj.name');
    }
}
