<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Form\DataTransformer;

use App\Form\DataTransformer\DurationStringToSecondsTransformer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;

#[CoversClass(DurationStringToSecondsTransformer::class)]
class DurationStringToSecondsTransformerTest extends TestCase
{
    private DurationStringToSecondsTransformer $sut;

    protected function setUp(): void
    {
        $this->sut = new DurationStringToSecondsTransformer();
    }

    public static function getValidTestDataTransform(): array
    {
        return [
            ['0:00', '0'],
            ['123:00', '442800'],
            ['123:00', 442800],
            ['0:00', 0],
            ['2:00', 7213], // by default no seconds are returned
            [null, null],
        ];
    }

    public static function getInvalidTestDataTransform(): array
    {
        return [
            [''],
            ['xxx'],
        ];
    }

    #[DataProvider('getValidTestDataTransform')]
    public function testTransform(?string $expected, string|int|null $transform): void
    {
        self::assertEquals($expected, $this->sut->transform($transform));
    }

    #[DataProvider('getInvalidTestDataTransform')]
    public function testInvalidTransformThrowsException(string $transform): void
    {
        $value = $this->sut->transform($transform);
        self::assertNull($value);
    }

    /**
     * @return array<int, array<int, string|int|float|null>>
     */
    public static function getValidTestDataReverseTransform(): array
    {
        return [
            ['2h3s', 7203],
            ['0:00', 0],
            ['0', null],
            [null, null],
            ['87600000000:00:00', 315360000000000],
            [87600000000, 315360000000000], // int will be treated we could argue if this is a correct behavior
            [87599999999.5, 315359999998200], // only int can be used as hourly input
        ];
    }

    /**
     * @return array<int, array<int, string|int>>
     */
    public static function getInvalidTestDataReverseTransform(): array
    {
        return [
            ['xxx'],
            [':::'],
            ['0::0'],
            // too large
            ['87600000000:00:01'],
            // too large
            [315360000000001],
        ];
    }

    #[DataProvider('getValidTestDataReverseTransform')]
    public function testReverseTransform(string|int|float|null $transform, ?int $expected): void
    {
        /* @phpstan-ignore argument.type */
        self::assertEquals($expected, $this->sut->reverseTransform($transform));
    }

    #[DataProvider('getInvalidTestDataReverseTransform')]
    public function testInvalidReverseTransformThrowsException(string|int $transform): void
    {
        $this->expectException(TransformationFailedException::class);

        /* @phpstan-ignore argument.type */
        $this->sut->reverseTransform($transform);
    }

    /**
     * @return array<int, array{0: string, 1: int}>
     */
    public static function getNegativeTestDataReverseTransform(): array
    {
        return [
            ['-1', -3600],
            ['-1.5', -5400],
            ['-1:30', -5400],
            ['-0:30:15', -1815],
        ];
    }

    #[DataProvider('getNegativeTestDataReverseTransform', false)]
    public function testNegativeReverseTransformThrowsExceptionByDefault(string $transform): void
    {
        $this->expectException(TransformationFailedException::class);

        $this->sut->reverseTransform($transform);
    }

    #[DataProvider('getNegativeTestDataReverseTransform')]
    public function testNegativeReverseTransformWithAllowNegative(string $transform, int $expected): void
    {
        $sut = new DurationStringToSecondsTransformer(true);

        self::assertEquals($expected, $sut->reverseTransform($transform));
    }
}
