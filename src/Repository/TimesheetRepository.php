<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Repository;

use App\Entity\Activity;
use App\Entity\ActivityRate;
use App\Entity\Customer;
use App\Entity\CustomerRate;
use App\Entity\Project;
use App\Entity\ProjectRate;
use App\Entity\RateInterface;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\TimesheetMeta;
use App\Entity\User;
use App\Model\Revenue;
use App\Model\TimesheetStatistic;
use App\Repository\Loader\TimesheetLoader;
use App\Repository\Paginator\LoaderQueryPaginator;
use App\Repository\Paginator\PaginatorInterface;
use App\Repository\Query\TimesheetQuery;
use App\Repository\Query\TimesheetQueryHint;
use App\Repository\Result\TimesheetResult;
use App\Repository\Search\SearchConfiguration;
use App\Repository\Search\SearchHelper;
use App\Utils\Pagination;
use DateInterval;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Exception;
use InvalidArgumentException;

/**
 * @extends EntityRepository<Timesheet>
 */
class TimesheetRepository extends EntityRepository
{
    /**
     * @var array<class-string, bool>
     */
    private array $hasTeamRestrictions = [];

    /** @deprecated since 2.0.35 */
    public const STATS_QUERY_DURATION = 'duration';
    /** @deprecated since 2.0.35 */
    public const STATS_QUERY_RATE = 'rate';
    /** @deprecated since 2.0.35 */
    public const STATS_QUERY_USER = 'users';
    /** @deprecated since 2.0.35 */
    public const STATS_QUERY_AMOUNT = 'amount';
    /** @deprecated since 2.0.35 */
    public const STATS_QUERY_ACTIVE = 'active';

    /**
     * Fetches the raw data of a timesheet, to allow comparison e.g. of submitted and previously stored data.
     *
     * @param int $id
     * @return array
     */
    public function getRawData(int $id): array
    {
        $qb = $this->createQueryBuilder('t');
        $qb
            ->select([
                't.rate',
                't.begin',
                't.end',
                't.duration',
                't.hourlyRate',
                't.billable',
                'IDENTITY(p.customer) as customer',
                'IDENTITY(t.project) as project',
                'IDENTITY(t.activity) as activity',
                'IDENTITY(t.user) as user'
            ])
            ->leftJoin(Project::class, 'p', Join::WITH, 'p.id = t.project')
            ->andWhere($qb->expr()->eq('t.id', ':id'))
            ->setParameter('id', $id)
        ;

        return $qb->getQuery()->getOneOrNullResult();
    }

    public function delete(Timesheet $timesheet): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->remove($timesheet);
        $entityManager->flush();
    }

    /**
     * @param Timesheet[] $timesheets
     * @throws Exception
     */
    public function deleteMultiple(iterable $timesheets): void
    {
        $em = $this->getEntityManager();
        $em->beginTransaction();

        try {
            foreach ($timesheets as $timesheet) {
                $em->remove($timesheet);
            }
            $em->flush();
            $em->commit();
        } catch (Exception $ex) {
            $em->rollback();
            throw $ex;
        }
    }

    public function begin(): void
    {
        $this->getEntityManager()->beginTransaction();
    }

    public function commit(): void
    {
        $this->getEntityManager()->flush();
        $this->getEntityManager()->commit();
    }

    public function rollback(): void
    {
        $this->getEntityManager()->rollback();
    }

    public function save(Timesheet $timesheet): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->persist($timesheet);
        $entityManager->flush();
    }

    /**
     * @param Timesheet[] $timesheets
     * @throws Exception
     */
    public function saveMultiple(array $timesheets): void
    {
        $em = $this->getEntityManager();
        $em->beginTransaction();

        try {
            foreach ($timesheets as $timesheet) {
                $em->persist($timesheet);
            }
            $em->flush();
            $em->commit();
        } catch (Exception $ex) {
            $em->rollback();
            throw $ex;
        }
    }

    /**
     * @param self::STATS_QUERY_* $type
     * @return int|mixed
     * @deprecated since 2.0.35
     */
    public function getStatistic(string $type, ?\DateTimeInterface $begin, ?\DateTimeInterface $end, ?User $user, ?bool $billable = null): mixed
    {
        @trigger_error('Repository method getStatistic() is deprecated, use explicit methods instead', E_USER_DEPRECATED);

        switch ($type) {
            case 'active':
                return $this->countActiveEntries($user);
            case 'duration':
                return $this->getDurationForTimeRange($begin, $end, $user, $billable);
            case 'rate':
                return $this->getRevenue($begin, $end, $user);
            case 'users':
                return $this->countActiveUsers($begin, $end, $billable);
            case 'amount':
                return $this->queryTimeRange('COUNT(t.id)', $begin, $end, $user, $billable);
        }

        throw new InvalidArgumentException('Invalid query type: ' . $type); // @phpstan-ignore-line
    }

    public function getDurationForTimeRange(?\DateTimeInterface $begin, ?\DateTimeInterface $end, ?User $user, ?bool $billable = null): int
    {
        $tmp = $this->queryTimeRange('COALESCE(SUM(t.duration), 0)', $begin, $end, $user, $billable);

        if (!is_numeric($tmp)) {
            return 0;
        }

        return (int) $tmp;
    }

    /**
     * @param User|null $currentUser if given, only records visible to this user are included
     * @return array<Revenue>
     */
    public function getRevenue(?\DateTimeInterface $begin, ?\DateTimeInterface $end, ?User $user, ?User $currentUser = null): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb
            ->from(Timesheet::class, 't')
            ->addSelect('COALESCE(SUM(t.rate), 0) as revenue')
            ->addSelect('c.currency as currency')
            ->leftJoin('t.project', 'p')
            ->leftJoin('p.customer', 'c')
            ->groupBy('c.currency')
            ->andWhere($qb->expr()->eq('t.billable', ':billable'))
            ->setParameter('billable', true);

        if ($begin !== null) {
            $qb->andWhere($qb->expr()->between('t.begin', ':from', ':to'))
                ->setParameter('from', $begin)
                ->setParameter('to', $end);
        }

        if ($user !== null) {
            $qb->andWhere('t.user = :user')
                ->setParameter('user', $user);
        }

        if ($currentUser !== null) {
            $this->addPermissionCriteriaForUser($qb, $currentUser);
        }

        $all = [];
        foreach ($qb->getQuery()->getArrayResult() as $item) {
            $all[] = new Revenue($item['currency'], $item['revenue']);
        }

        return $all;
    }

    /**
     * @param string|string[] $select
     * @return int|mixed
     */
    private function queryTimeRange(string|array $select, ?\DateTimeInterface $begin, ?\DateTimeInterface $end, ?User $user, ?bool $billable = null, ?User $currentUser = null): mixed
    {
        $selects = $select;
        if (!\is_array($select)) {
            $selects = [$select];
        }

        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->from(Timesheet::class, 't');
        foreach ($selects as $s) {
            $qb->addSelect($s);
        }

        if (!empty($begin)) {
            $qb
                ->andWhere($qb->expr()->gte('t.begin', ':from'))
                ->setParameter('from', $begin);
        }

        if (!empty($end)) {
            $qb
                ->andWhere($qb->expr()->lte('t.end', ':to'))
                ->setParameter('to', $end);
        }

        if (null !== $user) {
            $qb->andWhere('t.user = :user')
                ->setParameter('user', $user);
        }

        if (null !== $billable) {
            $qb->andWhere('t.billable = :billable')
                ->setParameter('billable', $billable);
        }

        if (null !== $currentUser) {
            $this->addPermissionCriteriaForUser($qb, $currentUser);
        }

        if (\is_array($select)) {
            /* @phpstan-ignore-next-line */
            return $qb->getQuery()->getOneOrNullResult();
        }

        /* @phpstan-ignore-next-line */
        $result = $qb->getQuery()->getSingleScalarResult();

        return empty($result) ? 0 : $result;
    }

    /**
     * @param User|null $currentUser if given, only records visible to this user are included
     */
    public function getUserStatistics(User $user, ?User $currentUser = null): TimesheetStatistic
    {
        $stats = new TimesheetStatistic();

        $allTimeData = $this->queryTimeRange([
            'COALESCE(SUM(t.duration), 0) as duration',
            'COALESCE(SUM(t.rate), 0) as rate',
            'COUNT(t.id) as amount'
        ], null, null, $user, null, $currentUser);

        $stats->setAmountTotal($allTimeData['rate']);
        $stats->setDurationTotal($allTimeData['duration']);
        $stats->setRecordsTotal($allTimeData['amount']);

        $data = $this->getRevenue(null, null, $user, $currentUser);
        foreach ($data as $row) {
            $stats->setRateTotalBillable($stats->getRateTotalBillable() + $row->getAmount());
        }

        $timezone = new \DateTimeZone($user->getTimezone());
        $begin = new DateTime('first day of this month 00:00:00', $timezone);
        $end = new DateTime('last day of this month 23:59:59', $timezone);

        $monthData = $this->queryTimeRange(
            [
                'COALESCE(SUM(t.rate), 0) as rate',
                'COALESCE(SUM(t.duration), 0) as duration'
            ],
            $begin,
            $end,
            $user,
            null,
            $currentUser
        );

        $stats->setAmountThisMonth($monthData['rate']);
        $stats->setDurationThisMonth($monthData['duration']);

        $data = $this->getRevenue($begin, $end, $user, $currentUser);
        foreach ($data as $row) {
            $stats->setRateThisMonthBillable($stats->getRateThisMonthBillable() + $row->getAmount());
        }

        return $stats;
    }

    /**
     * @return Timesheet[]
     */
    public function getActiveEntries(?User $user = null, bool $ticktack = false): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->select('t')
            ->from(Timesheet::class, 't')
            ->andWhere($qb->expr()->isNull('t.end'))
            ->orderBy('t.begin', 'DESC');

        if (null !== $user) {
            $qb->andWhere('t.user = :user');
            $qb->setParameter('user', $user);
        }

        if ($ticktack) {
            $qb->setMaxResults(1);

            return $qb->getQuery()->getResult();
        }

        return $this->getHydratedResultsByQuery($qb);
    }

    /**
     * @return int<0, max>
     */
    public function countActiveEntries(?User $user = null): int
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->select($qb->expr()->count('t'))
            ->from(Timesheet::class, 't')
            ->andWhere($qb->expr()->isNull('t.end'))
        ;

        if (null !== $user) {
            $qb
                ->andWhere('t.user = :user')
                ->groupBy('t.user')
                ->setParameter('user', $user)
            ;
        }

        return (int) $qb->getQuery()->getSingleScalarResult(); // @phpstan-ignore-line
    }

    /**
     * Statistics only include stopped records, use this to find the running ones.
     *
     * @return int<0, max>
     */
    public function countActiveEntriesForEntity(Customer|Project|Activity $entity): int
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb->select($qb->expr()->count('t'))
            ->from(Timesheet::class, 't')
            ->andWhere($qb->expr()->isNull('t.end'))
            ->setParameter('entity', $entity)
        ;

        if ($entity instanceof Customer) {
            $qb->join('t.project', 'p')->andWhere('p.customer = :entity');
        } elseif ($entity instanceof Project) {
            $qb->andWhere('t.project = :entity');
        } else {
            $qb->andWhere('t.activity = :entity');
        }

        return (int) $qb->getQuery()->getSingleScalarResult(); // @phpstan-ignore-line
    }

    /**
     * @return int<0, max>
     */
    public function countActiveUsers(?\DateTimeInterface $begin, ?\DateTimeInterface $end, ?bool $billable = null): int
    {
        $tmp = $this->queryTimeRange('COUNT(DISTINCT(t.user))', $begin, $end, null, $billable);

        if (!is_numeric($tmp)) {
            return 0;
        }

        return (int) $tmp; // @phpstan-ignore-line
    }

    /**
     * Customers, projects and activities can be limited to teams.
     *
     * Each of the three permission criteria costs a join and two correlated sub-queries per
     * row. If no entity of a type is assigned to a team, "SIZE(x.teams) = 0" is true for every
     * row, so the criteria are a no-op and can be skipped entirely - including the join.
     *
     * All three flags are answered by one statement, because three separate DQL queries would
     * cause three round-trips, for a question that can be answered by looking at three join tables.
     *
     * @param class-string $entity
     */
    private function hasTeamRestrictions(string $entity): bool
    {
        if (\count($this->hasTeamRestrictions) === 0) {
            $em = $this->getEntityManager();
            $selects = [];
            $aliases = [];

            foreach ([Project::class, Customer::class, Activity::class] as $i => $class) {
                $mapping = $em->getClassMetadata($class)->getAssociationMapping('teams');
                if (!isset($mapping['joinTable']['name']) || !\is_string($mapping['joinTable']['name'])) {
                    throw new \RuntimeException('Missing join table for team association of ' . $class);
                }

                $alias = 'has_teams_' . $i;
                $aliases[$alias] = $class;
                $selects[] = \sprintf('EXISTS(SELECT 1 FROM %s) AS %s', $mapping['joinTable']['name'], $alias);
            }

            $result = $em->getConnection()->fetchAssociative('SELECT ' . implode(', ', $selects));

            foreach ($aliases as $alias => $class) {
                $this->hasTeamRestrictions[$class] = \is_array($result) && (bool) $result[$alias];
            }
        }

        return $this->hasTeamRestrictions[$entity];
    }

    /**
     * This method causes me some headaches ...
     *
     * Returns the aliases the caller has to join for the added criteria: "p" (project),
     * "c" (customer) and "a" (activity). An empty list means no criteria were added.
     * If a prefix is given, the caller has to prepend it to the returned aliases when joining.
     *
     * Especially the following question is still un-answered!
     *
     * Should a teamlead:
     * 1. see all records of his team-members, even if they recorded times for projects invisible to him
     * 2. only see records for projects which can be accessed by him (current situation)
     *
     * @param array<Team> $teams
     * @return array<string>
     */
    private function addPermissionCriteria(QueryBuilder $qb, ?User $user = null, array $teams = [], string $prefix = ''): array
    {
        // make sure that all queries without a user see all projects
        if (null === $user && $teams === []) {
            return [];
        }

        // make sure that admins see all timesheet records
        if (null !== $user && $user->canSeeAllData()) {
            return [];
        }

        $checkProject = $this->hasTeamRestrictions(Project::class);
        $checkCustomer = $this->hasTeamRestrictions(Customer::class);
        // activities can be limited to teams as well, the voter (see TimesheetVoter and
        // RolePermissionManager::checkTeamAccessTimesheet) rejects those records, so the
        // listings have to hide them as well, see GHSA-c6j4-35fc-x3hw
        $checkActivity = $this->hasTeamRestrictions(Activity::class);

        // nothing is assigned to a team, so every record is visible to everyone
        if (!$checkProject && !$checkCustomer && !$checkActivity) {
            return [];
        }

        if (null !== $user) {
            $teams = array_merge($teams, $user->getTeams());
        }

        $aliases = [];

        if ($teams === []) {
            if ($checkCustomer) {
                $qb->andWhere('SIZE(' . $prefix . 'c.teams) = 0');
                $aliases[] = 'c';
            }
            if ($checkProject) {
                $qb->andWhere('SIZE(' . $prefix . 'p.teams) = 0');
                $aliases[] = 'p';
            }
            if ($checkActivity) {
                $qb->andWhere('SIZE(' . $prefix . 'a.teams) = 0');
                $aliases[] = 'a';
            }

            return $aliases;
        }

        if ($checkProject) {
            $qb->andWhere($qb->expr()->orX(
                'SIZE(' . $prefix . 'p.teams) = 0',
                $qb->expr()->isMemberOf(':' . $prefix . 'teams', $prefix . 'p.teams')
            ));
            $aliases[] = 'p';
        }

        if ($checkCustomer) {
            $qb->andWhere($qb->expr()->orX(
                'SIZE(' . $prefix . 'c.teams) = 0',
                $qb->expr()->isMemberOf(':' . $prefix . 'teams', $prefix . 'c.teams')
            ));
            $aliases[] = 'c';
        }

        if ($checkActivity) {
            $qb->andWhere($qb->expr()->orX(
                'SIZE(' . $prefix . 'a.teams) = 0',
                $qb->expr()->isMemberOf(':' . $prefix . 'teams', $prefix . 'a.teams')
            ));
            $aliases[] = 'a';
        }

        $ids = array_values(array_unique(array_map(function (Team $team) {
            return $team->getId();
        }, $teams)));

        $qb->setParameter($prefix . 'teams', $ids);

        return $aliases;
    }

    /**
     * Limits a query on timesheets (root alias "t") to the records the given user is allowed to see:
     * all of his own ones (like in his own timesheet listing) and the ones of other users, if he
     * has access to their customer, project and activity (like in the team timesheet listing).
     *
     * For reports, which build their own statistic queries instead of using a TimesheetQuery.
     *
     * All joins and parameters are prefixed with "permission_", so they cannot collide with the ones
     * from the caller or from plugins, which extend the query later on (TimesheetStatisticsQueryEvent).
     *
     * @internal
     */
    public function addPermissionCriteriaForUser(QueryBuilder $qb, User $user): void
    {
        $permissions = $this->getEntityManager()->createQueryBuilder();
        $aliases = $this->addPermissionCriteria($permissions, $user, [], 'permission_');

        if (\count($aliases) === 0) {
            return;
        }

        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->eq('t.user', ':permission_user'),
            $permissions->getDQLPart('where')
        ));
        $qb->setParameter('permission_user', $user);

        foreach ($permissions->getParameters() as $parameter) {
            $qb->setParameter($parameter->getName(), $parameter->getValue());
        }

        if (\in_array('p', $aliases, true) || \in_array('c', $aliases, true)) {
            $qb->leftJoin('t.project', 'permission_p');
        }

        if (\in_array('c', $aliases, true)) {
            $qb->leftJoin('permission_p.customer', 'permission_c');
        }

        if (\in_array('a', $aliases, true)) {
            $qb->leftJoin('t.activity', 'permission_a');
        }
    }

    /**
     * @return Pagination<Timesheet>
     */
    public function getPagerfantaForQuery(TimesheetQuery $query): Pagination
    {
        return new Pagination($this->getPaginatorForQuery($query), $query);
    }

    /**
     * @return int<0, max>
     */
    private function countTimesheetsForQuery(TimesheetQuery $query): int
    {
        $qb = $this->getQueryBuilderForQuery($query);
        $qb
            ->resetDQLPart('select')
            ->resetDQLPart('orderBy')
            ->select($qb->expr()->count('t'))
        ;

        return (int) $qb->getQuery()->getSingleScalarResult(); // @phpstan-ignore-line
    }

    /**
     * @return PaginatorInterface<Timesheet>
     */
    private function getPaginatorForQuery(TimesheetQuery $timesheetQuery): PaginatorInterface
    {
        $counter = $this->countTimesheetsForQuery($timesheetQuery);
        $query = $this->createTimesheetQuery($timesheetQuery);

        return new LoaderQueryPaginator(new TimesheetLoader($this->getEntityManager(), $timesheetQuery), $query, $counter);
    }

    /**
     * TODO @deprecated since 2.25 - use getTimesheetResult() with TimesheetQueryHint instead
     *
     * @return Timesheet[]
     */
    public function getTimesheetsForQuery(TimesheetQuery $query, bool $fullyHydrated = false): array
    {
        $qb = $this->getQueryBuilderForQuery($query);

        if ($fullyHydrated) {
            $query->addQueryHint(TimesheetQueryHint::CUSTOMER_META_FIELDS);
            $query->addQueryHint(TimesheetQueryHint::PROJECT_META_FIELDS);
            $query->addQueryHint(TimesheetQueryHint::ACTIVITY_META_FIELDS);
        }

        return $this->getHydratedResultsByQuery($qb, $query);
    }

    public function getTimesheetResult(TimesheetQuery $query): TimesheetResult
    {
        return new TimesheetResult(
            $query,
            $this->getEntityManager(),
            $this->getQueryBuilderForQuery($query),
            $this->createTimesheetQuery($query)
        );
    }

    /**
     * @return Timesheet[]
     */
    private function getHydratedResultsByQuery(QueryBuilder $qb, ?TimesheetQuery $timesheetQuery = null): array
    {
        /** @var Query<Timesheet> $query */
        $query = $qb->getQuery();
        $query = $this->prepareTimesheetQuery($query, $timesheetQuery);

        /** @var array<Timesheet> $timesheets */
        $timesheets = $query->getResult();

        $loader = new TimesheetLoader($qb->getEntityManager(), $timesheetQuery);
        $loader->loadResults($timesheets);

        return $timesheets;
    }

    public function getQueryBuilderForQuery(TimesheetQuery $query): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $requiresProject = false;
        $requiresCustomer = false;
        $requiresActivity = false;

        $qb
            ->select('t')
            ->from(Timesheet::class, 't')
        ;

        $orderBy = $query->getOrderBy();
        switch ($orderBy) {
            case 'project':
                $orderBy = 'p.name';
                $requiresProject = true;
                break;
            case 'customer':
                $requiresCustomer = true;
                $orderBy = 'c.name';
                break;
            case 'activity':
                $requiresActivity = true;
                $orderBy = 'a.name';
                break;
            default:
                $orderBy = 't.' . $orderBy;
                break;
        }

        $qb->addOrderBy($orderBy, $query->getOrder());
        // add the primary key as a stable tie-breaker, otherwise records sharing
        // the same value in the sort column have no deterministic order and can be
        // returned on more than one page (or skipped entirely) when paginating (#4881)
        $qb->addOrderBy('t.id', $query->getOrder());

        $user = [];
        if (null !== $query->getUser()) {
            $user[] = $query->getUser();
        }

        $user = array_merge($user, $query->getUsers());

        // this pre-selects the users for listings and is intentionally narrower than the access check for a single
        // record: timesheets of users without team are not listed for teamleads, but they are allowed to access
        // them, see RolePermissionManager::checkTeamAccessTimesheet()
        if (\count($user) === 0 && null !== ($currentUser = $query->getCurrentUser()) && !$currentUser->canSeeAllData()) {
            // make sure that the user himself is in the list of users, if he is part of a team
            // if teams are used and the user is not a teamlead, the list of users would be empty and then leading to NOT limit the select by user IDs
            $user[] = $currentUser;

            if (!$query->hasTeams()) {
                foreach ($currentUser->getTeams() as $team) {
                    if ($currentUser->isTeamleadOf($team)) {
                        $query->addTeam($team);
                    }
                }
            }
        }

        foreach ($query->getTeams() as $team) {
            foreach ($team->getUsers() as $teamUser) {
                $user[] = $teamUser;
            }
        }

        $userIds = array_unique(array_map(function (User $user) {
            return $user->getId();
        }, $user));

        if (\count($userIds) > 0) {
            $qb->andWhere($qb->expr()->in('t.user', $userIds));
        }

        if (null !== $query->getBegin()) {
            $qb->andWhere($qb->expr()->gte('t.begin', ':begin'))
                ->setParameter('begin', $query->getBegin());
        }

        if ($query->isRunning()) {
            $qb->andWhere($qb->expr()->isNull('t.end'));
        } elseif ($query->isStopped()) {
            $qb->andWhere($qb->expr()->isNotNull('t.end'));
        }

        if (null !== $query->getEnd()) {
            $qb->andWhere($qb->expr()->lte('t.begin', ':end'))
                ->setParameter('end', $query->getEnd());
        }

        if ($query->isExported()) {
            $qb->andWhere('t.exported = :exported')->setParameter('exported', true, Types::BOOLEAN);
        } elseif ($query->isNotExported()) {
            $qb->andWhere('t.exported = :exported')->setParameter('exported', false, Types::BOOLEAN);
        }

        if ($query->isBillable()) {
            $qb->andWhere('t.billable = :billable')->setParameter('billable', true, Types::BOOLEAN);
        } elseif ($query->isNotBillable()) {
            $qb->andWhere('t.billable = :billable')->setParameter('billable', false, Types::BOOLEAN);
        }

        if (null !== $query->getModifiedAfter()) {
            $qb->andWhere($qb->expr()->gte('t.modifiedAt', ':modified_at'))
                ->setParameter('modified_at', $query->getModifiedAfter());
        }

        if ($query->hasActivities()) {
            $qb->andWhere($qb->expr()->in('t.activity', ':activity'))
                ->setParameter('activity', $query->getActivities());
        }

        if ($query->hasProjects()) {
            $qb->andWhere($qb->expr()->in('t.project', ':project'))
                ->setParameter('project', $query->getProjects());
        }

        if ($query->hasCustomers()) {
            $requiresCustomer = true;
            $qb->andWhere($qb->expr()->in('p.customer', ':customer'))
                ->setParameter('customer', $query->getCustomers());
        }

        $tags = $query->getTags();
        if (\count($tags) > 0) {
            $qb->andWhere($qb->expr()->isMemberOf(':tags', 't.tags'))
                ->setParameter('tags', $tags);
        }

        $permissionAliases = $this->addPermissionCriteria($qb, $query->getCurrentUser(), $query->getTeams());

        $configuration = new SearchConfiguration(
            ['t.description'],
            TimesheetMeta::class,
            'timesheet'
        );
        $helper = new SearchHelper($configuration);
        $helper->addSearchTerm($qb, $query);

        $needsCustomer = $requiresCustomer || \in_array('c', $permissionAliases, true);
        // the customer is only reachable through the project
        $needsProject = $requiresProject || $needsCustomer || \in_array('p', $permissionAliases, true);
        $needsActivity = $requiresActivity || \in_array('a', $permissionAliases, true);

        if ($needsProject) {
            $qb->leftJoin('t.project', 'p');
        }

        if ($needsCustomer) {
            $qb->leftJoin('p.customer', 'c');
        }

        if ($needsActivity) {
            $qb->leftJoin('t.activity', 'a');
        }

        if ($query->getMaxResults() !== null) {
            $qb->setMaxResults($query->getMaxResults());
        }

        return $qb;
    }

    /**
     * @param User $user the user whose recent activities are fetched
     * @param User|null $currentUser the user who requests the data and whose permissions apply (defaults to $user)
     * @return Timesheet[]
     */
    public function getRecentActivities(User $user, ?\DateTimeInterface $startFrom = null, int $limit = 10, ?User $currentUser = null): array
    {
        return $this->findTimesheetsById(
            $currentUser ?? $user,
            $this->getRecentActivityIds($user, $startFrom, $limit, $currentUser)
        );
    }

    /**
     * @param User $user the user whose recent activities are fetched
     * @param User|null $currentUser the user who requests the data and whose permissions apply (defaults to $user)
     * @return array<int>
     */
    public function getRecentActivityIds(User $user, ?\DateTimeInterface $startFrom = null, int $limit = 10, ?User $currentUser = null): array
    {
        // find the highest timesheet ID per project/activity combination used by the user,
        // then return the $limit most recently used combinations (highest ID = most recent).
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select($qb->expr()->max('t.id') . ' AS maxid')
            ->from(Timesheet::class, 't')
            ->andWhere($qb->expr()->eq('t.user', ':user'))
            ->groupBy('t.project', 't.activity')
            ->orderBy('maxid', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('user', $user)
        ;

        if (null !== $startFrom) {
            $qb->andWhere($qb->expr()->gte('t.begin', ':begin'))
                ->setParameter('begin', \DateTimeImmutable::createFromInterface($startFrom), Types::DATETIME_IMMUTABLE);
        }

        $permissionAliases = $this->addPermissionCriteria($qb, $currentUser ?? $user);

        if (\in_array('p', $permissionAliases, true) || \in_array('c', $permissionAliases, true)) {
            $qb->join('t.project', 'p');
        }

        if (\in_array('c', $permissionAliases, true)) {
            $qb->join('p.customer', 'c');
        }

        if (\in_array('a', $permissionAliases, true)) {
            $qb->join('t.activity', 'a');
        }

        return array_column($qb->getQuery()->getScalarResult(), 'maxid');
    }

    /**
     * @param User $currentUser the user who requests the data and whose permissions apply
     * @param array<int> $ids
     * @return array<Timesheet>
     */
    public function findTimesheetsById(User $currentUser, array $ids): array
    {
        if (\count($ids) === 0) {
            return [];
        }

        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('t')
            ->from(Timesheet::class, 't')
            ->andWhere($qb->expr()->in('t.id', $ids))
            ->orderBy('t.end', 'DESC')
        ;

        $qb->join('t.project', 'p');
        $qb->join('p.customer', 'c');
        if ($this->hasTeamRestrictions(Activity::class)) {
            $qb->leftJoin('t.activity', 'a');
        }

        $this->addPermissionCriteria($qb, $currentUser);

        return $this->getHydratedResultsByQuery($qb);
    }

    /**
     * @param Timesheet[]|int[] $timesheets
     */
    public function setExported(array $timesheets): void
    {
        $em = $this->getEntityManager();
        $em->beginTransaction();

        try {
            $qb = $em->createQueryBuilder();
            $qb
                ->update(Timesheet::class, 't')
                ->set('t.exported', ':exported')
                ->where($qb->expr()->in('t.id', ':ids'))
                ->setParameter('exported', true, Types::BOOLEAN)
                ->setParameter('ids', $timesheets)
                ->getQuery()
                ->execute();

            $em->commit();
        } catch (\Exception $ex) {
            $em->rollback();
        }
    }

    /**
     * @return RateInterface[]
     */
    public function findMatchingRates(Timesheet $timesheet): array
    {
        $user = $timesheet->getUser();
        $activity = $timesheet->getActivity();
        $project = $timesheet->getProject();
        $customer = $project?->getCustomer();

        $results = [];

        if ($activity?->getId() !== null) {
            $qb = $this->getEntityManager()->createQueryBuilder();
            $qb->select('r, u, a')
                ->from(ActivityRate::class, 'r')
                ->leftJoin('r.user', 'u')
                ->leftJoin('r.activity', 'a')
                ->andWhere($qb->expr()->eq('r.activity', ':activity'))
                ->setParameter('activity', $activity)
            ;
            $this->addRateUserCriteria($qb, $user);
            $results = array_merge($results, $qb->getQuery()->getResult());
        }

        if ($project?->getId() !== null) {
            $qb = $this->getEntityManager()->createQueryBuilder();
            $qb->select('r, u, p')
                ->from(ProjectRate::class, 'r')
                ->leftJoin('r.user', 'u')
                ->leftJoin('r.project', 'p')
                ->andWhere($qb->expr()->eq('r.project', ':project'))
                ->setParameter('project', $project)
            ;
            $this->addRateUserCriteria($qb, $user);
            $results = array_merge($results, $qb->getQuery()->getResult());
        }

        if ($customer?->getId() !== null) {
            $qb = $this->getEntityManager()->createQueryBuilder();
            $qb->select('r, u, c')
                ->from(CustomerRate::class, 'r')
                ->leftJoin('r.user', 'u')
                ->leftJoin('r.customer', 'c')
                ->andWhere($qb->expr()->eq('r.customer', ':customer'))
                ->setParameter('customer', $customer)
            ;
            $this->addRateUserCriteria($qb, $user);
            $results = array_merge($results, $qb->getQuery()->getResult());
        }

        return $results;
    }

    private function addRateUserCriteria(QueryBuilder $qb, ?User $user): void
    {
        if ($user?->getId() === null) {
            $qb->andWhere($qb->expr()->isNull('r.user'));

            return;
        }

        $qb
            ->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->eq('r.user', ':user'),
                    $qb->expr()->isNull('r.user')
                )
            )
            ->setParameter('user', $user)
        ;
    }

    public function hasRecordForTime(Timesheet $timesheet): bool
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb
            ->select($qb->expr()->count('t'))
            ->from(Timesheet::class, 't')
        ;

        $or = $qb->expr()->orX(
            $qb->expr()->between(':begin', 't.begin', 't.end')
        );

        if (null !== $timesheet->getEnd()) {
            $or->add($qb->expr()->between(':end', 't.begin', 't.end'));
            $or->add($qb->expr()->between('t.begin', ':begin', ':end'));
            $or->add($qb->expr()->between('t.end', ':begin', ':end'));
            $end = clone $timesheet->getEnd();
            $end->sub(new DateInterval('PT1S'));
            $qb->setParameter('end', $end);
        }

        // one second is added, because people normally either use the calendar / times which are rounded to the full minute
        // for an existing entry like 12:45-13:00 it is impossible to add a new one from 13:00-13:15 as the between() query find the first one
        // by adding one second the between() select will not match any longer

        $begin = clone $timesheet->getBegin();
        $begin->add(new DateInterval('PT1S'));

        $qb
            ->andWhere($qb->expr()->eq('t.user', ':user'))
            ->andWhere($qb->expr()->isNotNull('t.end'))
            ->andWhere($or)
            ->setParameter('begin', $begin)
            ->setParameter('user', $timesheet->getUser()->getId())
        ;

        // if we edit an existing entry, make sure we do not find "the same entry" when only updating eg. the description
        if ($timesheet->getId() !== null) {
            $qb->andWhere($qb->expr()->neq('t.id', $timesheet->getId()));
        }

        try {
            $result = (int) $qb->getQuery()->getSingleScalarResult();
        } catch (Exception $ex) {
            return true;
        }

        return $result > 0;
    }

    /**
     * @return Query<Timesheet>
     */
    private function createTimesheetQuery(TimesheetQuery $timesheetQuery): Query
    {
        $query = $this->getQueryBuilderForQuery($timesheetQuery)->getQuery();
        $query = $this->prepareTimesheetQuery($query, $timesheetQuery);

        return $query;
    }

    /**
     * @param Query<Timesheet> $query
     * @return Query<Timesheet>
     */
    public function prepareTimesheetQuery(Query $query, ?TimesheetQuery $timesheetQuery = null): Query
    {
        $this->getEntityManager()->getConfiguration()->setEagerFetchBatchSize(300);

        $query->setFetchMode(Timesheet::class, 'meta', ClassMetadata::FETCH_EAGER);
        $query->setFetchMode(Timesheet::class, 'activity', ClassMetadata::FETCH_EAGER);
        $query->setFetchMode(Timesheet::class, 'project', ClassMetadata::FETCH_EAGER);
        $query->setFetchMode(Timesheet::class, 'user', ClassMetadata::FETCH_EAGER);

        return $query;
    }
}
