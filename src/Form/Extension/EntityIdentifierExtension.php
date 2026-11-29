<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\Extension;

use App\Form\ChoiceList\IdentifierRangeChoiceLoader;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\ChoiceList\Loader\ChoiceLoaderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Entity choices are submitted by their ID, which is stored as 32-bit integer.
 *
 * MySQL silently finds no entity for out-of-range IDs (resulting in an invalid choice),
 * while PostgreSQL raises an error. Out-of-range values are ignored before the database is queried,
 * so they result in an invalid choice on all databases.
 */
final class EntityIdentifierExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [EntityType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->addNormalizer('choice_loader', static function (Options $options, mixed $choiceLoader): mixed {
            if (!$choiceLoader instanceof ChoiceLoaderInterface) {
                return $choiceLoader;
            }

            $entityManager = $options['em'];
            $class = $options['class'];
            if (!$entityManager instanceof EntityManagerInterface || !\is_string($class) || !class_exists($class)) {
                return $choiceLoader;
            }

            $metadata = $entityManager->getClassMetadata($class);
            $identifier = $metadata->getIdentifierFieldNames();
            if (\count($identifier) !== 1 || !\in_array($metadata->getTypeOfField($identifier[0]), [Types::INTEGER, Types::SMALLINT], true)) {
                return $choiceLoader;
            }

            return new IdentifierRangeChoiceLoader($choiceLoader);
        });
    }
}
