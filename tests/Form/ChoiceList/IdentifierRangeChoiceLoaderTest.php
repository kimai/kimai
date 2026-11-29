<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Form\ChoiceList;

use App\Form\ChoiceList\IdentifierRangeChoiceLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\ChoiceList\ArrayChoiceList;
use Symfony\Component\Form\ChoiceList\ChoiceListInterface;
use Symfony\Component\Form\ChoiceList\Loader\ChoiceLoaderInterface;

#[CoversClass(IdentifierRangeChoiceLoader::class)]
class IdentifierRangeChoiceLoaderTest extends TestCase
{
    public function testOutOfRangeIdentifiersAreIgnored(): void
    {
        $inner = new RecordingChoiceLoader();
        $sut = new IdentifierRangeChoiceLoader($inner);

        $reader = new class() {
            public function getIdValue(?object $object = null): string
            {
                return '';
            }
        };

        $sut->loadChoicesForValues(['1', '99999999999', '2147483647', '2147483648'], $reader->getIdValue(...));
        self::assertSame([0 => '1', 2 => '2147483647'], $inner->values);
    }

    public function testCustomValuesAreNotFiltered(): void
    {
        $inner = new RecordingChoiceLoader();
        $sut = new IdentifierRangeChoiceLoader($inner);

        $sut->loadChoicesForValues(['foo', '99999999999'], fn (object $tag): string => 'name');
        self::assertSame(['foo', '99999999999'], $inner->values);
    }
}

final class RecordingChoiceLoader implements ChoiceLoaderInterface
{
    /** @var array<mixed> */
    public array $values = [];

    public function loadChoiceList(?callable $value = null): ChoiceListInterface
    {
        return new ArrayChoiceList([]);
    }

    public function loadChoicesForValues(array $values, ?callable $value = null): array
    {
        $this->values = $values;

        return [];
    }

    public function loadValuesForChoices(array $choices, ?callable $value = null): array
    {
        return [];
    }
}
