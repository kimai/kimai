<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Expr\From;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;

/**
 * Sorts NULL values the same way on every database: first for ASC, last for DESC.
 *
 * MySQL and MariaDB treat NULL as the smallest value, PostgreSQL as the largest one.
 * DQL has no "NULLS FIRST / LAST" syntax, so the portable SQL emulation is used on PostgreSQL:
 * a hidden "is null" flag is sorted before the field itself.
 *
 * The flag is only added where it is needed: on PostgreSQL and for fields that can be NULL
 * (nullable column, or reached via a LEFT JOIN). All other queries are unchanged and can still
 * use an index for the ordering.
 *
 * @see https://www.jooq.org/doc/latest/manual/sql-building/sql-statements/select-statement/order-by-clause/order-by-nulls-ordering
 */
final class NullOrdering
{
    public static function addOrderBy(QueryBuilder $qb, string $field, ?string $order = null): void
    {
        $order = strtoupper($order ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

        if (self::needsNullFlag($qb) && self::isNullable($qb, $field)) {
            $flag = 'nullsort_' . preg_replace('/[^a-zA-Z0-9]/', '_', $field);
            $qb->addSelect(\sprintf('CASE WHEN %s IS NULL THEN 0 ELSE 1 END AS HIDDEN %s', $field, $flag));
            $qb->addOrderBy($flag, $order);
        }

        $qb->addOrderBy($field, $order);
    }

    /**
     * MySQL and MariaDB already sort NULL values first for ASC and last for DESC.
     */
    private static function needsNullFlag(QueryBuilder $qb): bool
    {
        return $qb->getEntityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    private static function isNullable(QueryBuilder $qb, string $field): bool
    {
        if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\.([a-zA-Z_][a-zA-Z0-9_]*)$/', $field, $matches) !== 1) {
            return false;
        }

        $resolved = self::resolveAlias($qb, $matches[1]);
        if ($resolved === null) {
            return false;
        }

        [$metadata, $viaLeftJoin] = $resolved;
        $property = $matches[2];

        if ($metadata->hasField($property)) {
            return $viaLeftJoin || $metadata->isNullable($property);
        }

        if ($metadata->hasAssociation($property) && $metadata->isSingleValuedAssociation($property)) {
            if ($viaLeftJoin) {
                return true;
            }
            $mapping = $metadata->getAssociationMapping($property);
            if (!$mapping->isToOneOwningSide()) {
                // the inverse side of a one-to-one association has no column and can always be NULL
                return true;
            }
            foreach ($mapping->joinColumns as $joinColumn) {
                if ($joinColumn->nullable !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{0: ClassMetadata<object>, 1: bool}|null the metadata of the alias and whether it was reached via a LEFT JOIN
     */
    private static function resolveAlias(QueryBuilder $qb, string $alias, int $depth = 0): ?array
    {
        if ($depth > 10) {
            return null;
        }

        $em = $qb->getEntityManager();

        /** @var array<From> $froms */
        $froms = $qb->getDQLPart('from');
        foreach ($froms as $from) {
            if ($from->getAlias() === $alias) {
                return [$em->getClassMetadata($from->getFrom()), false];
            }
        }

        /** @var array<string, array<Join>> $joinParts */
        $joinParts = $qb->getDQLPart('join');
        foreach ($joinParts as $joins) {
            foreach ($joins as $join) {
                if ($join->getAlias() !== $alias) {
                    continue;
                }

                $isLeftJoin = $join->getJoinType() === Join::LEFT_JOIN;
                $path = explode('.', $join->getJoin());

                if (\count($path) !== 2) {
                    // joined by entity class name (arbitrary join), the condition decides about NULL values
                    if (!class_exists($join->getJoin())) {
                        return null;
                    }

                    return [$em->getClassMetadata($join->getJoin()), $isLeftJoin];
                }

                $parent = self::resolveAlias($qb, $path[0], $depth + 1);
                if ($parent === null || !$parent[0]->hasAssociation($path[1])) {
                    return null;
                }

                return [
                    $em->getClassMetadata($parent[0]->getAssociationTargetClass($path[1])),
                    $isLeftJoin || $parent[1],
                ];
            }
        }

        return null;
    }
}
