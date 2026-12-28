<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\Type;

use App\Entity\Team;
use App\Entity\User;
use App\Repository\Query\TeamQuery;
use App\Repository\TeamRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<Team>
 */
final class TeamType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class' => Team::class,
            'label' => 'team',
            'teamlead_only' => true,
            'choice_label' => function (Team $team): ?string {
                return $team->getName();
            },
            'documentation' => [
                'type' => 'array',
                'items' => ['type' => 'integer', 'description' => 'Team IDs'],
                'description' => 'Array of Team IDs',
            ],
        ]);

        $resolver->setDefault('query_builder', function (Options $options): \Closure {
            return function (TeamRepository $repo) use ($options): QueryBuilder {
                /** @var User $user */
                $user = $options['user'];
                $query = new TeamQuery();
                $query->setCurrentUser($user);

                if (!$options['teamlead_only']) {
                    $query->setTeams($user->getTeams());
                }

                return $repo->getQueryBuilderForFormType($query);
            };
        });
    }

    public function getParent(): string
    {
        return EntityType::class;
    }
}
