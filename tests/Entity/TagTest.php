<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Entity;

use App\Entity\Tag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Tag::class)]
class TagTest extends TestCase
{
    public function testDefaultValues(): void
    {
        $sut = new Tag();
        self::assertNull($sut->getId());
        self::assertNull($sut->getName());
        self::assertNull($sut->getColor());
    }

    public function testSetterAndGetter(): void
    {
        $sut = new Tag();

        self::assertIsString($sut->getColorSafe());
        self::assertInstanceOf(Tag::class, $sut->setName('foo'));
        self::assertSame('foo', $sut->getName());
        self::assertSame('foo', (string) $sut);
        self::assertSame('#e135f4', $sut->getColorSafe());

        $sut->setName(null);
        self::assertNull($sut->getName());
        self::assertNull($sut->getColor());
        self::assertIsString($sut->getColorSafe());

        $sut->setColor('#fffccc');
        self::assertSame('#fffccc', $sut->getColor());
        self::assertSame('#fffccc', $sut->getColorSafe());
    }
}
