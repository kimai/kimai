<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Calendar;

use App\Calendar\CalendarService;
use App\Calendar\RecentActivitiesSource;
use App\Entity\User;
use App\Repository\TimesheetRepository;
use App\Tests\Mocks\SystemConfigurationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(CalendarService::class)]
class CalendarServiceTest extends TestCase
{
    private function createService(TimesheetRepository $repository, int $maxEntries = 5): CalendarService
    {
        $configuration = SystemConfigurationFactory::createStub(['calendar' => ['dragdrop_amount' => $maxEntries, 'dragdrop_data' => false]]);

        return new CalendarService($configuration, $repository, new EventDispatcher());
    }

    public function testGetDragAndDropResourcesWithDisabledSource(): void
    {
        $repository = $this->createMock(TimesheetRepository::class);
        $repository->expects($this->never())->method('getRecentActivities');

        $sut = $this->createService($repository, 0);

        self::assertSame([], $sut->getDragAndDropResources(new User()));
    }

    public function testGetDragAndDropResourcesUsesOwnPermissions(): void
    {
        $user = new User();

        $repository = $this->createMock(TimesheetRepository::class);
        $repository->expects($this->once())->method('getRecentActivities')->with($user, null, 5, null)->willReturn([]);

        $sources = $this->createService($repository)->getDragAndDropResources($user);

        self::assertCount(1, $sources);
        self::assertInstanceOf(RecentActivitiesSource::class, $sources[0]);
    }

    /**
     * A teamlead viewing the calendar of a team member must only see recent activities,
     * which are accessible to the teamlead (and not those visible to the member).
     */
    public function testGetDragAndDropResourcesForwardsCurrentUserForPermissions(): void
    {
        $member = new User();
        $teamlead = new User();

        $repository = $this->createMock(TimesheetRepository::class);
        $repository->expects($this->once())->method('getRecentActivities')->with($member, null, 5, $teamlead)->willReturn([]);

        $sources = $this->createService($repository)->getDragAndDropResources($member, $teamlead);

        self::assertCount(1, $sources);
    }
}
