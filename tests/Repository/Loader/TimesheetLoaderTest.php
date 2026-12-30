<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Repository\Loader;

use App\Entity\Timesheet;
use App\Repository\Loader\TimesheetLoader;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(TimesheetLoader::class)]
class TimesheetLoaderTest extends AbstractLoaderTestCase
{
    public function testLoadTagsWithEmptyResults(): void
    {
        $sut = new TimesheetLoader($this->getEntityManagerMock(0));
        $sut->loadTags([]);
    }

    public function testLoadTagsWithoutPersistedTimesheets(): void
    {
        $sut = new TimesheetLoader($this->getEntityManagerMock(0));
        $sut->loadTags([new Timesheet()]);
    }

    public function testLoadTagsInOneQuery(): void
    {
        $first = $this->createMock(Timesheet::class);
        $first->method('getId')->willReturn(1);
        $second = $this->createMock(Timesheet::class);
        $second->method('getId')->willReturn(2);

        $sut = new TimesheetLoader($this->getEntityManagerMock(1));
        $sut->loadTags([$first, $second, $first, new Timesheet()]);
    }

    public function testLoadResultsLoadsTagsWithoutOtherAssociations(): void
    {
        $timesheet = $this->createMock(Timesheet::class);
        $timesheet->expects($this->once())->method('getType')->willReturn('timesheet');
        $timesheet->method('getId')->willReturn(1);

        $sut = new TimesheetLoader($this->getEntityManagerMock(1));
        $sut->loadResults([$timesheet]);
    }
}
