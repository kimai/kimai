<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Utils;

use App\Utils\SearchTerm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[CoversClass(SearchTerm::class)]
class SearchTermTest extends TestCase
{
    public function testNormalSearchTerm(): void
    {
        $sut = new SearchTerm('foo bar test 1');
        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals('foo bar test 1', $sut->getOriginalSearch());
        self::assertEquals('foo bar test 1', (string) $sut);
        $expectedParts = [
            ['foo', null, false],
            ['bar', null, false],
            ['test', null, false],
            ['1', null, false],
        ];
        $i = 0;
        foreach ($sut->getParts() as $part) {
            $expected = $expectedParts[$i++];
            self::assertEquals($expected[0], $part->getTerm());
            self::assertEquals($expected[1], $part->getField());
            self::assertEquals($expected[2], $part->isExcluded());
        }
    }

    public function testWithMetaField(): void
    {
        $sut = new SearchTerm('foo:bar');
        self::assertFalse($sut->hasSearchTerm());
        self::assertEquals('foo:bar', $sut->getOriginalSearch());
        self::assertCount(1, $sut->getParts());
        $expectedParts = [
            ['foo', 'bar', false],
        ];
        $i = 0;
        foreach ($sut->getParts() as $part) {
            $expected = $expectedParts[$i++];
            self::assertEquals($expected[0], $part->getField());
            self::assertEquals($expected[1], $part->getTerm());
            self::assertEquals($expected[2], $part->isExcluded());
        }
    }

    public function testComplexWithMultipleAndDuplicateMetaFields(): void
    {
        $sut = new SearchTerm('foo:bar hello bar:!foo world test foo:bar2 wuff');
        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals('foo:bar hello bar:!foo world test foo:bar2 wuff', $sut->getOriginalSearch());
        self::assertCount(7, $sut->getParts());
        $expectedParts = [
            ['bar', 'foo', false],
            ['hello', null, false],
            ['foo', 'bar', true],
            ['world', null, false],
            ['test', null, false],
            ['bar2', 'foo', false],
            ['wuff', null, false],
        ];
        $i = 0;
        foreach ($sut->getParts() as $part) {
            $expected = $expectedParts[$i++];
            self::assertEquals($expected[0], $part->getTerm());
            self::assertEquals($expected[1], $part->getField());
            self::assertEquals($expected[2], $part->isExcluded());
        }
    }

    public function testIssue5221(): void
    {
        $sut = new SearchTerm('ABC-123: abcd: abcd');
        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals('ABC-123: abcd: abcd', $sut->getOriginalSearch());
        self::assertCount(3, $sut->getParts());
        $expectedParts = [
            ['ABC-123:', null, false],
            ['abcd:', null, false],
            ['abcd', null, false],
        ];
        $i = 0;
        foreach ($sut->getParts() as $part) {
            $expected = $expectedParts[$i++];
            self::assertEquals($expected[0], $part->getTerm());
            self::assertEquals($expected[1], $part->getField());
            self::assertEquals($expected[2], $part->isExcluded());
        }

        $sut = new SearchTerm('1 : 1:.');
        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals('1 : 1:.', $sut->getOriginalSearch());
        self::assertCount(3, $sut->getParts());
        $expectedParts = [
            ['1', null, false],
            [':', null, false],
            ['.', '1', false],
        ];
        $i = 0;
        foreach ($sut->getParts() as $part) {
            $expected = $expectedParts[$i++];
            self::assertEquals($expected[0], $part->getTerm());
            self::assertEquals($expected[1], $part->getField());
            self::assertEquals($expected[2], $part->isExcluded());
        }
    }

    public function testEmptySearchTerm(): void
    {
        $sut = new SearchTerm('ABC-123:"" abcd:"" abcd');
        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals('ABC-123:"" abcd:"" abcd', $sut->getOriginalSearch());
        self::assertCount(3, $sut->getParts());
        $expectedParts = [
            ['', 'ABC-123', false],
            ['', 'abcd', false],
            ['abcd', null, false],
        ];
        $i = 0;
        foreach ($sut->getParts() as $part) {
            $expected = $expectedParts[$i++];
            self::assertEquals($expected[0], $part->getTerm());
            self::assertEquals($expected[1], $part->getField());
            self::assertEquals($expected[2], $part->isExcluded());
        }
    }

    public function testWhitespaceIsNormalizedWhenTokenizing(): void
    {
        $sut = new SearchTerm(" \tfoo\tbar:baz\nhello  world\t ");

        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals(" \tfoo\tbar:baz\nhello  world\t ", $sut->getOriginalSearch());
        self::assertCount(4, $sut->getParts());

        $expectedParts = [
            ['foo', null, false],
            ['baz', 'bar', false],
            ['hello', null, false],
            ['world', null, false],
        ];
        $i = 0;
        foreach ($sut->getParts() as $part) {
            $expected = $expectedParts[$i++];
            self::assertEquals($expected[0], $part->getTerm());
            self::assertEquals($expected[1], $part->getField());
            self::assertEquals($expected[2], $part->isExcluded());
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getInternalOrInvalidFieldNames(): iterable
    {
        yield 'single underscore' => ['_foo:1'];
        yield 'single underscore uppercase' => ['_FOO:1'];
        yield 'single underscore excluded' => ['_foo:!1'];
        yield 'single underscore any value' => ['_foo:*'];
        yield 'single underscore missing' => ['_foo:~'];
        yield 'single underscore empty' => ['_foo:""'];
        yield 'only underscore' => ['_:1'];
        yield 'password reset' => ['__pw_reset__:1'];
        yield 'password reset link' => ['__pw_reset_link__:abc'];
        yield 'wizards' => ['__wizards__:intro'];
        yield 'uppercase internal' => ['__PW_RESET__:1'];
        yield 'excluded internal' => ['__pw_reset__:!1'];
        yield 'any value internal' => ['__pw_reset__:*'];
        yield 'missing internal' => ['__pw_reset__:~'];
        yield 'empty internal' => ['__pw_reset__:""'];
        yield 'fullwidth low line' => ['＿＿pw_reset＿＿:1'];
        yield 'fullwidth letters' => ['__ｐｗ_reset__:1'];
        yield 'mixed low line' => ['_＿pw_reset__:1'];
        yield 'umlaut' => ['Straße:1'];
        yield 'control character' => ["foo\x00bar:1"];
    }

    #[DataProvider('getInternalOrInvalidFieldNames')]
    public function testInternalOrInvalidFieldNamesAreRemoved(string $search): void
    {
        $sut = new SearchTerm($search . ' foo bar:baz');

        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals('foo', $sut->getSearchTerm());
        self::assertEquals(['bar' => 'baz'], $sut->getSearchFields());
        self::assertEquals($search . ' foo bar:baz', $sut->getOriginalSearch());
        self::assertCount(2, $sut->getParts());

        foreach ($sut->getParts() as $part) {
            self::assertStringStartsNotWith('_', (string) $part->getField());
        }
    }

    #[DataProvider('getInternalOrInvalidFieldNames')]
    public function testInternalFieldNameOnlyCreatesNoParts(string $search): void
    {
        $sut = new SearchTerm($search);

        self::assertFalse($sut->hasSearchTerm());
        self::assertEquals('', $sut->getSearchTerm());
        self::assertEquals([], $sut->getSearchFields());
        self::assertCount(0, $sut->getParts());
    }

    public function testTermsStartingWithUnderscoreAreNotRemoved(): void
    {
        // only field names are restricted, not the search terms or values
        $sut = new SearchTerm('_foo _bar: foo:_bar');

        self::assertTrue($sut->hasSearchTerm());
        self::assertEquals('_foo _bar:', $sut->getSearchTerm());
        self::assertEquals(['foo' => '_bar'], $sut->getSearchFields());
        self::assertCount(3, $sut->getParts());
    }

    public function testFieldNamesWithNonLeadingUnderscoresAreAllowed(): void
    {
        $sut = new SearchTerm('foo_bar:1 foo__bar:2 foo_:3 internal_rate:4 my-field:5 my.field:6');

        self::assertFalse($sut->hasSearchTerm());
        self::assertEquals([
            'foo_bar' => '1',
            'foo__bar' => '2',
            'foo_' => '3',
            'internal_rate' => '4',
            'my-field' => '5',
            'my.field' => '6',
        ], $sut->getSearchFields());
        self::assertCount(6, $sut->getParts());
    }

    public function testWhitespaceOnlySearchTermCreatesNoParts(): void
    {
        $sut = new SearchTerm(" \t \n ");

        self::assertFalse($sut->hasSearchTerm());
        self::assertCount(0, $sut->getParts());
        self::assertEquals([], $sut->getParts());
    }
}
