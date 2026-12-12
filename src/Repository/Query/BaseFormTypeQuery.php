<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Repository\Query;

use App\Doctrine\Identifier;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\User;

abstract class BaseFormTypeQuery
{
    /**
     * @var array<Activity|int>
     */
    private array $activities = [];
    /**
     * @var array<Project|int>
     */
    private array $projects = [];
    /**
     * @var array<Customer|int>
     */
    private array $customers = [];
    private ?User $user = null;
    /**
     * @var array<Team>
     */
    private array $teams = [];

    public function addActivity(Activity|int $activity): void
    {
        $this->activities[] = \is_int($activity) ? self::queryableId($activity) : $activity;
    }

    /**
     * @param array<Activity|int> $activities
     */
    public function setActivities(array $activities): void
    {
        $this->activities = [];
        foreach ($activities as $activity) {
            $this->addActivity($activity);
        }
    }

    /**
     * @return array<Activity|int>
     */
    public function getActivities(): array
    {
        return $this->activities;
    }

    public function hasActivities(): bool
    {
        return \count($this->activities) > 0;
    }

    public function addProject(Project|int $project): void
    {
        $this->projects[] = \is_int($project) ? self::queryableId($project) : $project;
    }

    /**
     * @param array<Project|int> $projects
     */
    public function setProjects(array $projects): void
    {
        $this->projects = [];
        foreach ($projects as $project) {
            $this->addProject($project);
        }
    }

    /**
     * @return array<Project|int>
     */
    public function getProjects(): array
    {
        return $this->projects;
    }

    public function hasProjects(): bool
    {
        return \count($this->projects) > 0;
    }

    /**
     * @param array<Customer|int> $customers
     */
    public function setCustomers(array $customers): void
    {
        $this->customers = [];
        foreach ($customers as $customer) {
            $this->addCustomer($customer);
        }
    }

    public function addCustomer(Customer|int $customer): void
    {
        $this->customers[] = \is_int($customer) ? self::queryableId($customer) : $customer;
    }

    /**
     * @return array<Customer|int>
     */
    public function getCustomers(): array
    {
        return $this->customers;
    }

    public function hasCustomers(): bool
    {
        return \count($this->customers) > 0;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function addTeam(Team $team): self
    {
        $this->teams[$team->getId()] = $team;

        return $this;
    }

    /**
     * @param array<Team> $teams
     */
    public function setTeams(array $teams): void
    {
        $this->teams = $teams;
    }

    /**
     * @return array<Team>
     */
    public function getTeams(): array
    {
        return array_values($this->teams);
    }

    /**
     * IDs outside the range of the ID column are replaced by 0, an ID that no entity has.
     * The filter still matches nothing, as before, and PostgreSQL can run the query.
     */
    private static function queryableId(int $id): int
    {
        return $id < 0 || $id > Identifier::MAX ? 0 : $id;
    }
}
