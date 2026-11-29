<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine;

use App\Doctrine\Identifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;

#[CoversClass(Identifier::class)]
class IdentifierTest extends TestCase
{
    /**
     * @return iterable<array{0: mixed, 1: bool}>
     */
    public static function getIsValidData(): iterable
    {
        yield [1, true];
        yield ['1', true];
        yield [2147483647, true];
        yield ['2147483647', true];
        yield ['000000000001', true];
        yield ['0000', false];
        yield [0, false];
        yield ['0', false];
        yield [-1, false];
        yield ['-1', false];
        yield [2147483648, false];
        yield ['2147483648', false];
        yield [PHP_INT_MAX, false];
        yield [(string) PHP_INT_MAX, false];
        yield ['', false];
        yield ['1.5', false];
        yield ['Invoice', false];
        yield [null, false];
        yield [1.0, false];
    }

    #[DataProvider('getIsValidData')]
    public function testIsValid(mixed $id, bool $expected): void
    {
        self::assertSame($expected, Identifier::isValid($id));
    }

    public function testIsOutOfRange(): void
    {
        self::assertFalse(Identifier::isOutOfRange(''));
        self::assertFalse(Identifier::isOutOfRange('foo'));
        self::assertFalse(Identifier::isOutOfRange('1'));
        self::assertFalse(Identifier::isOutOfRange('2147483647'));
        self::assertFalse(Identifier::isOutOfRange('0000000000002147483647'));
        self::assertTrue(Identifier::isOutOfRange('2147483648'));
        self::assertTrue(Identifier::isOutOfRange((string) PHP_INT_MAX));
        self::assertTrue(Identifier::isOutOfRange('99999999999999999999999'));
        self::assertFalse(Identifier::isOutOfRange('-1'));
        self::assertFalse(Identifier::isOutOfRange('-2147483648'));
        self::assertFalse(Identifier::isOutOfRange('-0002147483648'));
        self::assertTrue(Identifier::isOutOfRange('-2147483649'));
        self::assertTrue(Identifier::isOutOfRange('-99999999999999999999999'));
        self::assertFalse(Identifier::isOutOfRange('-'));
        self::assertFalse(Identifier::isOutOfRange('1-'));
    }

    /**
     * @return iterable<array{0: string, 1: bool}>
     */
    public static function getRouteRequirementData(): iterable
    {
        yield ['0', true];
        yield ['1', true];
        yield ['999999999', true];
        yield ['1999999999', true];
        yield ['2099999999', true];
        yield ['2147483639', true];
        yield ['2147483647', true];
        yield ['0000000000002147483647', true];
        yield ['2147483648', false];
        yield ['2147483650', false];
        yield ['2148000000', false];
        yield ['3100000000', false];
        yield ['9999999999', false];
        yield ['10000000000', false];
        yield [(string) PHP_INT_MAX, false];
        yield ['', false];
        yield ['-1', false];
        yield ['1a', false];
        yield ['foo', false];
    }

    #[DataProvider('getRouteRequirementData')]
    public function testRouteRequirement(string $id, bool $expected): void
    {
        $route = new Route('/foo/{id}/bar', requirements: ['id' => Identifier::ROUTE_REQUIREMENT]);
        $regex = $route->compile()->getRegex();

        self::assertSame($expected, preg_match($regex, '/foo/' . $id . '/bar') === 1);
    }

    public function testRouteRequirementMatchesIsValid(): void
    {
        foreach ([1, 9, 10, 99, 1000, 65535, 999999999, 1000000000, 2147483646, 2147483647, 2147483648, 4294967295, 9999999999] as $id) {
            $matches = preg_match('#^(?:' . Identifier::ROUTE_REQUIREMENT . ')$#', (string) $id) === 1;
            self::assertSame(Identifier::isValid((string) $id), $matches, 'ID ' . $id);
        }
    }
}
