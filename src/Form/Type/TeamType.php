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
use App\Form\EventListener\PreserveHiddenTeamsListener;
use App\Repository\Query\TeamQuery;
use App\Repository\TeamRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<Team>
 */
final class TeamType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $currentUser = $options['user'] ?? null;

        // admins see every team, so there is nothing that could be hidden from them
        if ($options['multiple'] !== true || !$currentUser instanceof User || $currentUser->canSeeAllData()) {
            return;
        }

        $listener = new PreserveHiddenTeamsListener($currentUser, $options['teamlead_only'] === true);

        $builder->addEventListener(FormEvents::PRE_SET_DATA, [$listener, 'collectHiddenTeams']);
        $builder->addEventListener(FormEvents::POST_SUBMIT, [$listener, 'restoreHiddenTeams']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'class' => Team::class,
            'label' => 'team',
            'teamlead_only' => true,
            'choice_label' => function (Team $team) {
                return $team->getName();
            },
            'documentation' => [
                'type' => 'array',
                'items' => ['type' => 'integer', 'description' => 'Team IDs'],
                'description' => 'Array of Team IDs',
            ],
        ]);

        $resolver->setDefault('query_builder', function (Options $options) {
            return function (TeamRepository $repo) use ($options) {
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
