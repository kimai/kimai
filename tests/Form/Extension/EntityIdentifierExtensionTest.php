<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Form\Extension;

use App\Entity\Customer;
use App\Entity\Tag;
use App\Form\ChoiceList\IdentifierRangeChoiceLoader;
use App\Form\Extension\EntityIdentifierExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;

#[CoversClass(EntityIdentifierExtension::class)]
#[CoversClass(IdentifierRangeChoiceLoader::class)]
#[Group('integration')]
class EntityIdentifierExtensionTest extends KernelTestCase
{
    public function testGetExtendedTypes(): void
    {
        self::assertSame([EntityType::class], iterator_to_array(EntityIdentifierExtension::getExtendedTypes()));
    }

    /**
     * @param array<string, mixed> $options
     * @param string|array<string> $data
     */
    private function submit(array $options, string|array $data): bool
    {
        $factory = self::getContainer()->get('form.factory');
        self::assertInstanceOf(FormFactoryInterface::class, $factory);

        $form = $factory->createNamed('entity', EntityType::class, null, $options);
        $form->submit($data);

        return $form->isValid();
    }

    public function testOutOfRangeIdIsInvalidChoice(): void
    {
        self::assertFalse($this->submit(['class' => Customer::class], '99999999999'));
    }

    public function testOutOfRangeIdsAreInvalidChoices(): void
    {
        self::assertFalse($this->submit(['class' => Customer::class, 'multiple' => true], ['1', '99999999999']));
    }

    public function testValidIdIsAccepted(): void
    {
        self::assertTrue($this->submit(['class' => Customer::class], '1'));
    }

    public function testCustomChoiceValueIsNotFiltered(): void
    {
        self::assertFalse($this->submit(['class' => Tag::class, 'choice_value' => 'name'], '99999999999'));
    }
}
