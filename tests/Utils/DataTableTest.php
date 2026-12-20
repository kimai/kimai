<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Utils;

use App\Repository\Query\BaseQuery;
use App\Repository\Query\TimesheetQuery;
use App\Utils\DataTable;
use App\Utils\Pagination;
use Pagerfanta\Adapter\ArrayAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

#[CoversClass(DataTable::class)]
class DataTableTest extends TestCase
{
    /**
     * @return DataTable<mixed>
     */
    private function createSut(?BaseQuery $query = null): DataTable
    {
        return new DataTable('foo_table', $query ?? new BaseQuery());
    }

    /**
     * @param array<mixed> $items
     * @return Pagination<mixed>
     */
    private function createPagination(array $items, ?BaseQuery $query = null): Pagination
    {
        return new Pagination(new ArrayAdapter($items), $query);
    }

    public function testDefaults(): void
    {
        $query = new BaseQuery();
        $sut = new DataTable('foo_table', $query);

        self::assertEquals('foo_table', $sut->getTableName());
        self::assertSame($query, $sut->getQuery());
        self::assertFalse($sut->hasResults());
        self::assertNull($sut->getResults());
        self::assertNull($sut->getPagination());
        self::assertNull($sut->getSearchForm());
        self::assertFalse($sut->hasBatchForm());
        self::assertNull($sut->getBatchForm());
        self::assertEquals([], $sut->getColumns());
        self::assertEquals([], $sut->getSortedColumnNames());
        self::assertFalse($sut->hasConfiguration());
        self::assertNull($sut->getPaginationRoute());
        self::assertNull($sut->getTitle());
        self::assertEquals('', $sut->getReloadEvents());
        self::assertEquals(['columnConfig' => false, 'sticky' => true], $sut->getOptions());
        self::assertCount(0, $sut);
    }

    public function testPagination(): void
    {
        $sut = $this->createSut();

        $pagination = $this->createPagination(['a', 'b', 'c']);
        $sut->setPagination($pagination);

        self::assertTrue($sut->hasResults());
        self::assertSame($pagination, $sut->getPagination());
        self::assertSame($pagination, $sut->getResults());
        self::assertCount(3, $sut);
        self::assertEquals(['a', 'b', 'c'], iterator_to_array($sut->getIterator()));

        $sut->setPagination(null);
        self::assertFalse($sut->hasResults());
        self::assertNull($sut->getPagination());
        self::assertCount(0, $sut);
    }

    public function testPaginationWithoutResults(): void
    {
        $sut = $this->createSut();
        $sut->setPagination($this->createPagination([]));

        self::assertFalse($sut->hasResults());
        self::assertNotNull($sut->getPagination());
        self::assertCount(0, $sut);
        self::assertEquals([], iterator_to_array($sut->getIterator()));
    }

    public function testCountReturnsTotalResultsWhileIteratorReturnsCurrentPage(): void
    {
        $query = new TimesheetQuery();
        $query->setPage(2);
        $query->setPageSize(2);

        $sut = $this->createSut($query);
        $sut->setPagination($this->createPagination([1, 2, 3, 4, 5], $query));

        self::assertCount(5, $sut);
        self::assertEquals([3, 4], array_values(iterator_to_array($sut->getIterator())));
    }

    public function testGetIteratorWithoutPaginationThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Must call setPagination() before getIterator()');

        $this->createSut()->getIterator();
    }

    public function testSearchForm(): void
    {
        $view = new FormView();
        $form = $this->createMock(FormInterface::class);
        $form->expects($this->once())->method('createView')->willReturn($view);

        $sut = $this->createSut();
        $sut->setSearchForm($form);
        self::assertSame($view, $sut->getSearchForm());

        $sut->setSearchForm(null);
        self::assertNull($sut->getSearchForm());
    }

    public function testBatchForm(): void
    {
        $view = new FormView();
        $form = $this->createMock(FormInterface::class);
        $form->expects($this->once())->method('createView')->willReturn($view);

        $sut = $this->createSut();
        $sut->setBatchForm($form);

        self::assertTrue($sut->hasBatchForm());
        self::assertSame($view, $sut->getBatchForm());
        self::assertEquals([
            'id' => [
                'class' => 'alwaysVisible multiCheckbox',
                'orderBy' => false,
                'title' => false,
                'batchUpdate' => true,
            ],
        ], $sut->getColumns());

        $sut->setBatchForm(null);
        self::assertFalse($sut->hasBatchForm());
        self::assertNull($sut->getBatchForm());
        // the id column is not removed again
        self::assertArrayHasKey('id', $sut->getColumns());
    }

    public function testBatchFormDoesNotOverwriteExistingIdColumn(): void
    {
        $sut = $this->createSut();
        $sut->addColumn('id', ['class' => 'my-id']);
        $sut->setBatchForm($this->createMock(FormInterface::class));

        self::assertEquals(['id' => ['class' => 'my-id']], $sut->getColumns());
    }

    public function testBatchFormNullDoesNotAddIdColumn(): void
    {
        $sut = $this->createSut();
        $sut->setBatchForm(null);

        self::assertFalse($sut->hasBatchForm());
        self::assertEquals([], $sut->getColumns());
    }

    public function testAddColumn(): void
    {
        $sut = $this->createSut();
        $sut->addColumn('name');
        $sut->addColumn('date', ['class' => 'text-nowrap', 'orderBy' => 'begin']);
        $sut->addColumn('duration', ['title' => 'foo', 'data' => ['bar' => 'baz']]);

        self::assertEquals([
            'name' => ['class' => ''],
            'date' => ['class' => 'text-nowrap', 'orderBy' => 'begin'],
            'duration' => ['title' => 'foo', 'data' => ['bar' => 'baz'], 'class' => ''],
        ], $sut->getColumns());

        self::assertEquals([
            'name' => [],
            'date' => [],
            'duration' => ['bar' => 'baz'],
        ], $sut->getSortedColumnNames());

        // re-adding a column replaces it but keeps its position
        $sut->addColumn('name', ['class' => 'w-100']);
        self::assertEquals(['name', 'date', 'duration'], array_keys($sut->getColumns()));
        self::assertEquals(['class' => 'w-100'], $sut->getColumns()['name']);
    }

    public function testSetColumns(): void
    {
        $sut = $this->createSut();
        $sut->addColumn('name');

        $columns = ['foo' => ['class' => 'bar'], 'hello' => ['data' => 'world']];
        $sut->setColumns($columns);

        self::assertEquals($columns, $sut->getColumns());
        self::assertEquals(['foo' => [], 'hello' => 'world'], $sut->getSortedColumnNames());
    }

    public function testConfiguration(): void
    {
        $sut = $this->createSut();
        self::assertFalse($sut->hasConfiguration());

        $sut->addColumn('name');
        self::assertTrue($sut->hasConfiguration());

        $sut->deactivateConfiguration();
        self::assertFalse($sut->hasConfiguration());
    }

    public function testPaginationRoute(): void
    {
        $sut = $this->createSut();
        $sut->setPaginationRoute('foo_route');
        self::assertEquals('foo_route', $sut->getPaginationRoute());

        $sut->setPaginationRoute(null);
        self::assertNull($sut->getPaginationRoute());
    }

    public function testTitle(): void
    {
        $sut = $this->createSut();
        $sut->setTitle('My table');
        self::assertEquals('My table', $sut->getTitle());
        self::assertEquals('My table', $sut->getOptions()['title'] ?? null);

        $sut->setTitle(null);
        self::assertNull($sut->getTitle());
        self::assertArrayNotHasKey('title', $sut->getOptions());
    }

    public function testReloadEvents(): void
    {
        $sut = $this->createSut();

        $sut->setReloadEvents('kimai.timesheetUpdate kimai.timesheetDelete');
        self::assertEquals('kimai.timesheetUpdate kimai.timesheetDelete', $sut->getReloadEvents());

        $sut->setReloadEvents(['kimai.customerUpdate', 'kimai.customerDelete']);
        self::assertEquals('kimai.customerUpdate kimai.customerDelete', $sut->getReloadEvents());

        $sut->addReloadEvent('kimai.projectUpdate');
        self::assertEquals('kimai.customerUpdate kimai.customerDelete kimai.projectUpdate', $sut->getReloadEvents());
        self::assertEquals('kimai.customerUpdate kimai.customerDelete kimai.projectUpdate', $sut->getOptions()['reload'] ?? null);

        $sut->setReloadEvents([]);
        self::assertEquals('', $sut->getReloadEvents());
        self::assertArrayNotHasKey('reload', $sut->getOptions());
    }

    public function testSticky(): void
    {
        $sut = $this->createSut();
        $sut->setSticky(false);
        self::assertFalse($sut->getOptions()['sticky']);

        $sut->setSticky();
        self::assertTrue($sut->getOptions()['sticky']);
    }

    public function testGetOptions(): void
    {
        $sut = $this->createSut();
        $sut->setSticky(false);
        $sut->setTitle('foo');
        $sut->addReloadEvent('kimai.test');
        $sut->setOption('foo', 'bar');
        $sut->setOption('number', 1);

        self::assertEquals([
            'foo' => 'bar',
            'number' => 1,
            'columnConfig' => false,
            'sticky' => false,
            'title' => 'foo',
            'reload' => 'kimai.test',
        ], $sut->getOptions());
    }

    public function testSetOptionCannotOverwriteInternalOptions(): void
    {
        $sut = $this->createSut();
        $sut->setTitle('real title');
        $sut->addReloadEvent('kimai.real');
        $sut->setOption('columnConfig', true);
        $sut->setOption('sticky', false);
        $sut->setOption('title', 'fake title');
        $sut->setOption('reload', 'kimai.fake');

        self::assertEquals([
            'columnConfig' => false,
            'sticky' => true,
            'title' => 'real title',
            'reload' => 'kimai.real',
        ], $sut->getOptions());
    }

    public function testSetOptionIsUsedIfTitleAndReloadAreNotSet(): void
    {
        $sut = $this->createSut();
        $sut->setOption('title', 'custom title');
        $sut->setOption('reload', 'kimai.custom');

        self::assertEquals([
            'columnConfig' => false,
            'sticky' => true,
            'title' => 'custom title',
            'reload' => 'kimai.custom',
        ], $sut->getOptions());
    }

    public function testSetOptionOverwritesPreviousValue(): void
    {
        $sut = $this->createSut();
        $sut->setOption('foo', 'bar');
        $sut->setOption('foo', 'baz');

        self::assertEquals('baz', $sut->getOptions()['foo'] ?? null);
    }
}
