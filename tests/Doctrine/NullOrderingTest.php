<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Doctrine;

use App\Doctrine\NullOrdering;
use App\Entity\Activity;
use App\Entity\Project;
use App\Entity\Timesheet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NullOrdering::class)]
class NullOrderingTest extends TestCase
{
    use StandaloneEntityManagerTrait;

    public function testNotNullableFieldIsSortedDirectly(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('p')->from(Project::class, 'p');
        NullOrdering::addOrderBy($qb, 'p.name', 'desc');

        self::assertSame('SELECT p FROM App\Entity\Project p ORDER BY p.name DESC', $qb->getDQL());
    }

    public function testNullableFieldIsSortedByNullFlagFirst(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('p')->from(Project::class, 'p');
        NullOrdering::addOrderBy($qb, 'p.end');

        self::assertSame(
            'SELECT p, CASE WHEN p.end IS NULL THEN 0 ELSE 1 END AS HIDDEN nullsort_p_end FROM App\Entity\Project p ORDER BY nullsort_p_end ASC, p.end ASC',
            $qb->getDQL()
        );
    }

    public function testFieldOfLeftJoinIsNullable(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('a')->from(Activity::class, 'a')->leftJoin('a.project', 'p');
        NullOrdering::addOrderBy($qb, 'p.name', 'DESC');

        self::assertStringContainsString('ORDER BY nullsort_p_name DESC, p.name DESC', $qb->getDQL());
    }

    public function testFieldOfInnerJoinIsNotNullable(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('t')->from(Timesheet::class, 't')->join('t.project', 'p');
        NullOrdering::addOrderBy($qb, 'p.name');

        self::assertStringEndsWith('ORDER BY p.name ASC', $qb->getDQL());
    }

    public function testNullableAssociation(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('a')->from(Activity::class, 'a');
        NullOrdering::addOrderBy($qb, 'a.project', 'DESC');

        self::assertStringContainsString('ORDER BY nullsort_a_project DESC, a.project DESC', $qb->getDQL());
    }

    public function testNotNullableAssociation(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('t')->from(Timesheet::class, 't');
        NullOrdering::addOrderBy($qb, 't.user');

        self::assertStringEndsWith('ORDER BY t.user ASC', $qb->getDQL());
    }

    public function testUnknownExpressionIsSortedDirectly(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('t')->from(Timesheet::class, 't');
        NullOrdering::addOrderBy($qb, 'x.foo');

        self::assertStringEndsWith('ORDER BY x.foo ASC', $qb->getDQL());
    }

    public function testNullsAreSortedFirstOnPostgreSql(): void
    {
        $qb = $this->createEntityManager('pdo_pgsql')->createQueryBuilder()->select('p')->from(Project::class, 'p');
        NullOrdering::addOrderBy($qb, 'p.end');

        $sql = $qb->getQuery()->getSQL();
        self::assertIsString($sql);
        self::assertStringContainsString('CASE WHEN k0_."end" IS NULL THEN 0 ELSE 1 END AS sclr_', $sql);
    }

    public function testNullableFieldIsSortedDirectlyOnMySql(): void
    {
        $qb = $this->createEntityManager('pdo_mysql')->createQueryBuilder()->select('p')->from(Project::class, 'p');
        NullOrdering::addOrderBy($qb, 'p.end', 'DESC');

        self::assertSame('SELECT p FROM App\\Entity\\Project p ORDER BY p.end DESC', $qb->getDQL());
    }
}
