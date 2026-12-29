<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Utils;

use App\Repository\Query\BaseQuery;
use App\Utils\DataTable;
use App\Utils\PageSetup;
use App\Utils\Pagination;
use Pagerfanta\Adapter\ArrayAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PageSetup::class)]
class PageSetupTest extends TestCase
{
    public function testDefaults(): void
    {
        $sut = new PageSetup('foo-bar');
        self::assertSame('foo-bar', $sut->getTitle());
        self::assertNull($sut->getActionName());
        self::assertEquals([], $sut->getActionPayload());
        self::assertSame('index', $sut->getActionView());
        self::assertSame('messages', $sut->getTranslationDomain());
        self::assertNull($sut->getHelp());
        self::assertNull($sut->getDataTable());
    }

    public function testSetter(): void
    {
        $dataTable = new DataTable('tadaaaaa', new BaseQuery(), new Pagination(new ArrayAdapter([])));
        $sut = new PageSetup('foo-bar');
        $sut->setDataTable($dataTable);
        $sut->setActionName('some-action');
        $sut->setHelp('kjhgkjhgkjhg');
        $sut->setActionView('custom');
        $sut->setActionPayload(['foo' => 'bar']);
        $sut->setTranslationDomain('footuluuu');

        self::assertSame('footuluuu', $sut->getTranslationDomain());
        self::assertSame('foo-bar', $sut->getTitle());
        self::assertSame('some-action', $sut->getActionName());
        self::assertEquals(['foo' => 'bar'], $sut->getActionPayload());
        self::assertSame('custom', $sut->getActionView());
        self::assertSame('kjhgkjhgkjhg', $sut->getHelp());
        self::assertSame($dataTable, $sut->getDataTable());
    }
}
