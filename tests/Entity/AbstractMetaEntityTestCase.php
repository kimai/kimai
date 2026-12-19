<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Entity;

use App\Entity\EntityWithMetaFields;
use App\Entity\MetaTableTypeInterface;
use App\Form\Type\DateTimePickerType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;

abstract class AbstractMetaEntityTestCase extends TestCase
{
    abstract protected function getEntity(): EntityWithMetaFields;

    abstract protected function getMetaEntity(): MetaTableTypeInterface;

    public function testDefaultValues(): void
    {
        $sut = $this->getMetaEntity();
        self::assertNull($sut->getLabel());
        self::assertNull($sut->getName());
        self::assertNull($sut->getType());
        self::assertNull($sut->getValue());
        self::assertNull($sut->getEntity());
        self::assertIsArray($sut->getConstraints());
        self::assertEmpty($sut->getConstraints());
        self::assertIsArray($sut->getOptions());
        self::assertEmpty($sut->getOptions());
        self::assertFalse($sut->isVisible());
        self::assertFalse($sut->isRequired());
        self::assertEquals(0, $sut->getOrder());
        self::assertNull($sut->getSection());
        self::assertNull($sut->getFormTheme());
        self::assertNull($sut->getViewTheme());
    }

    public function testSetterAndGetter(): void
    {
        $sut = $this->getMetaEntity();
        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setName('foo-bar'));
        self::assertEquals('foo-bar', $sut->getName());

        self::assertEquals('foo-bar', $sut->getLabel());
        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setLabel('Wohoooo !!!!!'));
        self::assertEquals('Wohoooo !!!!!', $sut->getLabel());
        self::assertEquals('foo-bar', $sut->getName());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setisVisible(true));
        self::assertTrue($sut->isVisible());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setIsRequired(true));
        self::assertTrue($sut->isRequired());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setValue('hello world'));
        self::assertEquals('hello world', $sut->getValue());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setValue(956.32));
        self::assertEquals(956.32, $sut->getValue());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setType(DateTimePickerType::class));
        self::assertEquals(DateTimePickerType::class, $sut->getType());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setOrder(7));
        self::assertEquals(7, $sut->getOrder());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->addConstraint(new Length(['max' => 10])));
        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->addConstraint(new NotNull([])));
        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->addConstraint(new NotBlank([])));
        self::assertCount(3, $sut->getConstraints());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setConstraints([new Length(['min' => 2])]));
        self::assertCount(1, $sut->getConstraints());

        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setOptions(['foo' => 'bar']));
        self::assertCount(1, $sut->getOptions());

        $entity = $this->getEntity();
        self::assertInstanceOf(MetaTableTypeInterface::class, $sut->setEntity($entity));
        self::assertSame($entity, $sut->getEntity());

        $sut->setSection('foo');
        self::assertEquals('foo', $sut->getSection());
        $sut->setSection(null);
        self::assertNull($sut->getSection());
    }

    public function testMerge(): void
    {
        $entity1 = $this->getEntity();
        $entity2 = $this->getEntity();
        $meta1 = $this->getMetaEntity();
        $meta1->setName('foo');
        $meta1->setValue('bar');
        $meta1->setType('blub');
        $meta1->setEntity($entity1);
        $meta1->setConstraints([new NotNull()]);
        $meta1->setOptions(['foo' => 'bar', 'bar' => 'foo']);
        $meta1->setSection('hello');

        self::assertEquals('foo', $meta1->getName());
        self::assertEquals('bar', $meta1->getValue());
        self::assertEquals('blub', $meta1->getType());
        self::assertEquals('foo', $meta1->getLabel());
        self::assertEquals('hello', $meta1->getSection());
        self::assertFalse($meta1->isRequired());
        self::assertFalse($meta1->isVisible());
        self::assertSame($entity1, $meta1->getEntity());
        self::assertCount(1, $meta1->getConstraints());
        self::assertCount(2, $meta1->getOptions());

        $meta2 = $this->getMetaEntity();
        $meta2->setName('foo2');
        $meta2->setLabel('TRALALA');
        $meta2->setValue('bar2');
        $meta2->setType('blub2');
        $meta2->setSection('world');
        $meta2->setEntity($entity2);
        $meta2->setIsRequired(true);
        $meta2->setIsVisible(true);
        $meta2->setOrder(93);
        $meta2->setConstraints([new NotBlank(), new Length(['min' => 1])]);
        $meta2->setOptions(['foo1' => 'bar1']);

        self::assertInstanceOf(MetaTableTypeInterface::class, $meta1->merge($meta2));

        self::assertEquals('foo', $meta1->getName());
        self::assertEquals('bar', $meta1->getValue());
        self::assertEquals('blub2', $meta1->getType());
        self::assertEquals('TRALALA', $meta1->getLabel());
        self::assertEquals('world', $meta1->getSection());
        self::assertEquals(93, $meta1->getOrder());
        self::assertTrue($meta1->isRequired());
        self::assertTrue($meta1->isVisible());
        self::assertSame($entity1, $meta1->getEntity());
        self::assertCount(2, $meta1->getConstraints());
        self::assertCount(1, $meta1->getOptions());
        self::assertEquals(['foo1' => 'bar1'], $meta1->getOptions());
    }

    public function testThemes(): void
    {
        $sut = $this->getMetaEntityWithThemes('form/foo.html.twig', null);
        self::assertSame('form/foo.html.twig', $sut->getFormTheme());
        self::assertNull($sut->getViewTheme());

        $sut = $this->getMetaEntityWithThemes(null, 'view/foo.html.twig');
        self::assertNull($sut->getFormTheme());
        self::assertSame('view/foo.html.twig', $sut->getViewTheme());
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string|null, 2: string|null, 3: string|null, 4: string|null, 5: string|null}>
     */
    public static function getMergeThemesData(): iterable
    {
        // existing form theme, existing view theme, merged form theme, merged view theme, expected form theme, expected view theme
        yield 'nothing set' => [null, null, null, null, null, null];
        yield 'both are applied' => [null, null, 'form/new', 'view/new', 'form/new', 'view/new'];
        yield 'both are replaced' => ['form/old', 'view/old', 'form/new', 'view/new', 'form/new', 'view/new'];
        yield 'null keeps existing' => ['form/old', 'view/old', null, null, 'form/old', 'view/old'];
        yield 'only form theme is replaced' => ['form/old', 'view/old', 'form/new', null, 'form/new', 'view/old'];
        yield 'only view theme is replaced' => ['form/old', 'view/old', null, 'view/new', 'form/old', 'view/new'];
    }

    #[DataProvider('getMergeThemesData')]
    public function testMergeThemes(?string $form, ?string $view, ?string $mergeForm, ?string $mergeView, ?string $expectedForm, ?string $expectedView): void
    {
        $sut = $this->getMetaEntityWithThemes($form, $view);
        $meta = $this->getMetaEntityWithThemes($mergeForm, $mergeView);

        $sut->merge($meta);

        self::assertSame($expectedForm, $sut->getFormTheme());
        self::assertSame($expectedView, $sut->getViewTheme());

        // the merged object must not be changed
        self::assertSame($mergeForm, $meta->getFormTheme());
        self::assertSame($mergeView, $meta->getViewTheme());
    }

    private function getMetaEntityWithThemes(?string $formTheme, ?string $viewTheme): MetaTableTypeInterface
    {
        $meta = $this->getMetaEntity();

        // the setters are not part of the interface, only of the trait
        self::assertTrue(method_exists($meta, 'setFormTheme'));
        self::assertTrue(method_exists($meta, 'setViewTheme'));

        if ($formTheme !== null) {
            $meta->setFormTheme($formTheme);
        }

        if ($viewTheme !== null) {
            $meta->setViewTheme($viewTheme);
        }

        return $meta;
    }
}
