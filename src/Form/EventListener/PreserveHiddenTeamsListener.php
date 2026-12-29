<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\EventListener;

use App\Entity\Team;
use App\Entity\User;
use Doctrine\Common\Collections\Collection;
use Symfony\Component\Form\FormEvent;

/**
 * Keeps teams, which the editing user is not allowed to see, in the submitted form data.
 *
 * TeamType only lists the teams the editing user is teamlead of (or a member of), but the
 * form writes the submitted list back into the entity. Without this listener a teamlead
 * saving such a form would remove every team they cannot see (see #6441).
 */
final class PreserveHiddenTeamsListener
{
    /**
     * @var Team[]
     */
    private array $preservedTeams = [];

    public function __construct(private readonly User $user, private readonly bool $teamleadOnly = true)
    {
    }

    public function collectHiddenTeams(FormEvent $event): void
    {
        $teams = $event->getData();

        if ($teams instanceof Collection) {
            $teams = $teams->toArray();
        }

        if (!\is_array($teams)) {
            return;
        }

        foreach ($teams as $team) {
            if ($team instanceof Team && !$this->isVisible($team)) {
                $this->preservedTeams[] = $team;
            }
        }
    }

    public function restoreHiddenTeams(FormEvent $event): void
    {
        $teams = $event->getData();

        if ($teams instanceof Collection) {
            foreach ($this->preservedTeams as $team) {
                if (!$teams->contains($team)) {
                    $teams->add($team);
                }
            }

            return;
        }

        if (!\is_array($teams)) {
            return;
        }

        foreach ($this->preservedTeams as $team) {
            if (!\in_array($team, $teams, true)) {
                $teams[] = $team;
            }
        }

        $event->setData($teams);
    }

    /**
     * Mirrors the visibility rules of the TeamType query builder.
     */
    private function isVisible(Team $team): bool
    {
        if ($team->isTeamlead($this->user)) {
            return true;
        }

        return !$this->teamleadOnly && $this->user->isInTeam($team);
    }
}
