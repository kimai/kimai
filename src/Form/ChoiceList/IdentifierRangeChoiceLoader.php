<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\ChoiceList;

use App\Doctrine\Identifier;
use Symfony\Component\Form\ChoiceList\ChoiceListInterface;
use Symfony\Component\Form\ChoiceList\Loader\ChoiceLoaderInterface;

/**
 * Ignores submitted values that cannot be an entity ID, because they exceed the range of the ID column.
 *
 * MySQL silently finds no entity for such values, while PostgreSQL raises an error.
 * Ignored values are unknown choices, so the field becomes invalid on all databases.
 */
final class IdentifierRangeChoiceLoader implements ChoiceLoaderInterface
{
    public function __construct(private readonly ChoiceLoaderInterface $decoratedLoader)
    {
    }

    public function loadChoiceList(?callable $value = null): ChoiceListInterface
    {
        return $this->decoratedLoader->loadChoiceList($value);
    }

    public function loadChoicesForValues(array $values, ?callable $value = null): array
    {
        if ($this->isIdentifierValue($value)) {
            $values = array_filter($values, static fn (mixed $id): bool => !\is_string($id) || !Identifier::isOutOfRange($id));
        }

        return $this->decoratedLoader->loadChoicesForValues($values, $value);
    }

    /**
     * Only values created by the ID reader are entity IDs, which are queried in the database.
     * Custom choice values (e.g. a name) are compared in PHP and must not be filtered.
     *
     * @see \Symfony\Bridge\Doctrine\Form\ChoiceList\DoctrineChoiceLoader::doLoadChoicesForValues() uses the same detection
     */
    private function isIdentifierValue(?callable $value): bool
    {
        if (!$value instanceof \Closure) {
            return false;
        }

        $function = new \ReflectionFunction($value);

        return $function->getClosureThis() !== null && $function->getName() === 'getIdValue';
    }

    public function loadValuesForChoices(array $choices, ?callable $value = null): array
    {
        return $this->decoratedLoader->loadValuesForChoices($choices, $value);
    }
}
