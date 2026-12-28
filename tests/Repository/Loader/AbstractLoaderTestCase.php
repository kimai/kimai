<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Repository\Loader;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;

abstract class AbstractLoaderTestCase extends TestCase
{
    protected function getEntityManagerMock(int $createQueryBuilderCount, mixed $resultMock = null): EntityManager
    {
        $em = $this->createMock(EntityManager::class);
        $qb = $this->createMock(QueryBuilder::class);

        $query = $this->createMock(Query::class);
        $expr = $this->createMock(Expr::class);

        if ($resultMock !== null) {
            $query->method('execute')->willReturn($resultMock);
        }

        $expr->method('isNotNull')->willReturn('');
        $expr->method('in')->willReturn(new Expr\Func('', []));

        $qb->method('andWhere')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('expr')->willReturn($expr);
        $qb->method('from')->willReturnSelf();
        $qb->method('select')->willReturnSelf();
        $qb->method('leftJoin')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);
        $query->method('execute')->willReturn(null);

        $em->expects($this->exactly($createQueryBuilderCount))->method('createQueryBuilder')->willReturn($qb);

        return $em;
    }
}
