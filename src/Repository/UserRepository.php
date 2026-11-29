<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Repository;

use App\Doctrine\Identifier;
use App\Doctrine\NullOrdering;
use App\Entity\Invoice;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Repository\Loader\UserLoader;
use App\Repository\Paginator\LoaderQueryPaginator;
use App\Repository\Paginator\PaginatorInterface;
use App\Repository\Query\UserFormTypeQuery;
use App\Repository\Query\UserQuery;
use App\Repository\Query\VisibilityInterface;
use App\Repository\Search\SearchConfiguration;
use App\Repository\Search\SearchHelper;
use App\Utils\Pagination;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * @extends EntityRepository<User>
 * @template-implements UserProviderInterface<User>
 */
class UserRepository extends EntityRepository implements UserLoaderInterface, UserProviderInterface, PasswordUpgraderInterface
{
    public function deleteUserPreference(UserPreference $preference, bool $flush = false): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->remove($preference);
        if ($flush) {
            $entityManager->flush();
        }
    }

    public function updateLastLogin(User $user): void
    {
        if ($user->getId() === null) {
            return;
        }

        // the exact moment is not relevant (e.g. each API call)
        // we just want to know roughly when the user was last seen in the auth process
        $minWindow = new \DateTime('-15 minute', $user->getDateTimezone());
        $lastLogin = $user->getLastLogin();
        if ($lastLogin !== null && $lastLogin >= $minWindow) {
            return;
        }

        // prevent using entity manager and calculating changesets
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE kimai2_users SET last_login = ? WHERE id = ?',
            [new \DateTime('now', $user->getDateTimezone()), $user->getId()],
            [Types::DATETIME_MUTABLE, Types::INTEGER],
        );
    }

    public function saveUser(User $user): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->persist($user);
        $entityManager->flush();
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!($user instanceof User) || !$user->isInternalUser()) {
            return;
        }

        if ($user->getPassword() === $newHashedPassword) {
            return;
        }

        try {
            $user->setPassword($newHashedPassword);
            $this->saveUser($user);
        } catch (\Exception $ex) {
            // happens during login: if it fails, ignore it!
        }
    }

    public function getUserById(int $id): ?User
    {
        $users = $this->findByIds([$id]);

        if (\count($users) === 1) {
            return $users[0];
        }

        return null;
    }

    /**
     * @param int[] $userIds
     * @return User[]
     */
    public function findByIds(array $userIds): array
    {
        $ids = array_filter(
            array_unique($userIds),
            fn ($value) => Identifier::isValid($value)
        );

        if (\count($ids) === 0) {
            return [];
        }

        $qb = $this->createQueryBuilder('u');
        $qb
            ->where($qb->expr()->in('u.id', ':id'))
            ->setParameter('id', $ids)
        ;

        return $this->getUsers($this->prepareUserQuery($qb->getQuery()));
    }

    /**
     * Overwritten to fetch preferences when using the Profile controller actions.
     * Depends on the query, some magic mechanisms like the ParamConverter will use this method to fetch the user.
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object
    {
        if (\count($criteria) === 1 && isset($criteria['username']) && \is_string($criteria['username'])) {
            return $this->loadUserByIdentifier($criteria['username']);
        }

        return parent::findOneBy($criteria, $orderBy);
    }

    public function findByUsername(string $username): ?User
    {
        return parent::findOneBy(['username' => $username]);
    }

    /**
     * @return int<0, max>
     */
    public function countUser(?bool $enabled = null): int
    {
        if (null !== $enabled) {
            return $this->count(['enabled' => $enabled]);
        }

        return $this->count([]);
    }

    /**
     * @param string $identifier
     * @return User
     * @throws UserNotFoundException
     */
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        /** @var User|null $user */
        $user = $this->createQueryBuilder('u')
            ->select('u')
            ->where('u.username = :username')
            ->orWhere('u.email = :username')
            ->setParameter('username', $identifier)
            ->getQuery()
            ->getOneOrNullResult();

        if ($user === null) {
            throw new UserNotFoundException();
        }

        $loader = new UserLoader($this->getEntityManager(), true);
        $loader->loadResults([$user]);

        return $user;
    }

    public function refreshUser(UserInterface $user): User
    {
        // TODO 3.0 add a last_updated field to user and ONLY load this for comparison.
        // TODO then only execute the below code if last_updated != session.last_updated

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return $class === User::class;
    }

    public function getQueryBuilderForFormType(UserFormTypeQuery $query): QueryBuilder
    {
        $qb = $this->createQueryBuilder('u');

        if ($query->isShowVisible()) {
            $qb->andWhere($qb->expr()->eq('u.enabled', ':enabled'));
            $qb->setParameter('enabled', true, ParameterType::BOOLEAN);
        }

        $qb->andWhere($qb->expr()->eq('u.systemAccount', ':system'));
        $qb->setParameter('system', false, Types::BOOLEAN);
        $qb->addSelect("COALESCE(NULLIF(u.alias, ''), u.username) as HIDDEN userOrder");
        $qb->orderBy('userOrder', 'ASC');

        $this->addPermissionCriteria($qb, $query->getUser(), $query->getTeams());

        return $qb;
    }

    /**
     * @param Team[] $teams
     */
    private function addPermissionCriteria(QueryBuilder $qb, ?User $user = null, array $teams = []): void
    {
        // make sure that all queries without a user see all user
        if (null === $user && empty($teams)) {
            return;
        }

        // make sure that admins see all user
        if (null !== $user && $user->canSeeAllData()) {
            return;
        }

        $or = $qb->expr()->orX();

        // if no explicit team was requested and the user is part of some teams
        // then find all members of his teams (where he is teamlead)
        if (null !== $user && $user->isTeamlead()) {
            $userIds = [];
            foreach ($user->getTeams() as $team) {
                if ($team->isTeamlead($user)) {
                    foreach ($team->getUsers() as $teamMember) {
                        $userIds[] = $teamMember->getId();
                    }
                }
            }
            $userIds = array_unique($userIds);
            $qb->setParameter('teamMember', $userIds);
            $or->add($qb->expr()->in('u.id', ':teamMember'));
        }

        // if teams where requested, then select all team members
        if (\count($teams) > 0) {
            $userIds = [];
            foreach ($teams as $team) {
                foreach ($team->getUsers() as $teamMember) {
                    $userIds[] = $teamMember->getId();
                }
            }
            $userIds = array_unique($userIds);
            $qb->setParameter('userIds', $userIds);
            $or->add($qb->expr()->in('u.id', ':userIds'));
        }

        // and make sure, that the user himself is always returned
        if (null !== $user) {
            $or->add($qb->expr()->eq('u.id', ':self'));
            $qb->setParameter('self', $user);
        }

        if ($or->count() > 0) {
            $qb->andWhere($or);
        }
    }

    /**
     * @return User[]
     * @internal
     */
    public function findUsersWithRole(string $role): array
    {
        $query = new UserQuery();
        $query->setRole($role);
        $query->setVisibility(VisibilityInterface::SHOW_BOTH);

        return $this->getUsersForQuery($query);
    }

    private function getQueryBuilderForQuery(UserQuery $query): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb
            ->select('u')
            ->from(User::class, 'u')
        ;

        foreach ($query->getOrderGroups() as $orderBy => $order) {
            switch ($orderBy) {
                default:
                    $orderBy = 'u.' . $orderBy;
                    break;
            }
            NullOrdering::addOrderBy($qb, $orderBy, $order);
        }

        $this->addPermissionCriteria($qb, $query->getCurrentUser(), $query->getTeams());

        if (\count($query->getSearchTeams()) > 0) {
            $userIds = [];
            foreach ($query->getSearchTeams() as $team) {
                foreach ($team->getUsers() as $user) {
                    $userIds[] = $user->getId();
                }
            }
            $qb->andWhere($qb->expr()->in('u.id', ':searchTeams'));
            $qb->setParameter('searchTeams', array_unique($userIds));
        }

        if ($query->isShowVisible()) {
            $qb->andWhere($qb->expr()->eq('u.enabled', ':enabled'));
            $qb->setParameter('enabled', true, ParameterType::BOOLEAN);
        } elseif ($query->isShowHidden()) {
            $qb->andWhere($qb->expr()->eq('u.enabled', ':enabled'));
            $qb->setParameter('enabled', false, ParameterType::BOOLEAN);
        }

        if ($query->getRole() !== null) {
            $rolesWhere = 'JSON_TEXT(u.roles) LIKE :role';
            $qb->setParameter('role', '%' . $query->getRole() . '%');
            // a workaround, because ROLE_USER is not saved in the database
            if ($query->getRole() === User::ROLE_USER) {
                $rolesWhere .= ' OR JSON_TEXT(u.roles) LIKE :role1';
                $qb->setParameter('role1', '%{}');
            }
            $qb->andWhere($rolesWhere);
        }

        if ($query->getSystemAccount() !== null) {
            $qb->andWhere($qb->expr()->eq('u.systemAccount', ':system'));
            $qb->setParameter('system', $query->getSystemAccount(), Types::BOOLEAN);
        }

        $configuration = new SearchConfiguration(
            ['u.alias', 'u.title', 'u.accountNumber', 'u.email', 'u.username'],
            UserPreference::class,
            'user'
        );
        $configuration->setEntityFieldName('preferences');
        $helper = new SearchHelper($configuration);
        $helper->addSearchTerm($qb, $query);

        return $qb;
    }

    /**
     * @return Pagination<User>
     */
    public function getPagerfantaForQuery(UserQuery $query): Pagination
    {
        return new Pagination($this->getPaginatorForQuery($query), $query);
    }

    /**
     * @return int<0, max>
     */
    public function countUsersForQuery(UserQuery $query): int
    {
        $qb = $this->getQueryBuilderForQuery($query);
        $qb
            ->resetDQLPart('select')
            ->resetDQLPart('orderBy')
            ->select($qb->expr()->countDistinct('u.id'))
        ;

        return (int) $qb->getQuery()->getSingleScalarResult(); // @phpstan-ignore-line
    }

    /**
     * @return PaginatorInterface<User>
     */
    private function getPaginatorForQuery(UserQuery $userQuery): PaginatorInterface
    {
        $counter = $this->countUsersForQuery($userQuery);
        $query = $this->createUserQuery($userQuery);

        return new LoaderQueryPaginator(new UserLoader($this->getEntityManager()), $query, $counter);
    }

    /**
     * @param UserQuery $query
     * @return User[]
     */
    public function getUsersForQuery(UserQuery $query): array
    {
        return $this->getUsers($this->createUserQuery($query));
    }

    /**
     * @param Query<User> $query
     * @return User[]
     */
    public function getUsers(Query $query): array
    {
        /** @var array<User> $users */
        $users = $query->execute();

        $loader = new UserLoader($this->getEntityManager());
        $loader->loadResults($users);

        return $users;
    }

    public function deleteUser(User $delete, ?User $replace = null): void
    {
        $em = $this->getEntityManager();
        $em->beginTransaction();

        try {
            if (null !== $replace) {
                // DQL bulk updates do not quote join columns, but "user" is a reserved word in PostgreSQL
                $connection = $em->getConnection();
                $metadata = $em->getClassMetadata(Timesheet::class);
                $userColumn = $connection->quoteSingleIdentifier($metadata->getSingleAssociationJoinColumnName('user'));
                $connection->executeStatement(
                    \sprintf('UPDATE %s SET %s = ? WHERE %s = ?', $metadata->getTableName(), $userColumn, $userColumn),
                    [$replace->getId(), $delete->getId()],
                    [Types::INTEGER, Types::INTEGER],
                );

                $qb = $em->createQueryBuilder();
                $qb
                    ->update(Invoice::class, 'i')
                    ->set('i.user', ':replace')
                    ->where('i.user = :delete')
                    ->setParameter('delete', $delete->getId())
                    ->setParameter('replace', $replace->getId())
                    ->getQuery()
                    ->execute();
            }

            $em->remove($delete);
            $em->flush();
            $em->commit();
        } catch (\Exception $ex) {
            $em->rollback();
            throw $ex;
        }
    }

    /**
     * @return Query<User>
     */
    private function createUserQuery(UserQuery $userQuery): Query
    {
        $query = $this->getQueryBuilderForQuery($userQuery)->getQuery();
        $query = $this->prepareUserQuery($query);

        return $query;
    }

    /**
     * @param Query<User> $query
     * @return Query<User>
     */
    public function prepareUserQuery(Query $query): Query
    {
        $this->getEntityManager()->getConfiguration()->setEagerFetchBatchSize(300);

        // $query->setFetchMode(User::class, 'preferences', ClassMetadata::FETCH_EAGER);
        // $query->setFetchMode(User::class, 'supervisor', ClassMetadata::FETCH_EAGER);
        // $query->setFetchMode(User::class, 'memberships', ClassMetadata::FETCH_EAGER);

        return $query;
    }
}
