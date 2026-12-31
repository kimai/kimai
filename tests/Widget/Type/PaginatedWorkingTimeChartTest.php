<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Widget\Type;

use App\Entity\Activity;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\TimesheetRepository;
use App\Widget\Type\AbstractWidgetType;
use App\Widget\Type\PaginatedWorkingTimeChart;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PaginatedWorkingTimeChart::class)]
#[CoversClass(AbstractWidgetType::class)]
#[CoversClass(TimesheetRepository::class)]
class PaginatedWorkingTimeChartTest extends TestCase
{
    public function createSut(): PaginatedWorkingTimeChart
    {
        $repository = $this->createMock(TimesheetRepository::class);

        $sut = new PaginatedWorkingTimeChart($repository);
        $sut->setUser(new User());

        return $sut;
    }

    public function testDefaultValues(): void
    {
        $sut = $this->createSut();
        self::assertSame('PaginatedWorkingTimeChart', $sut->getId());
        self::assertSame('stats.yourWorkingHours', $sut->getTitle());
    }

    public function testSetter(): void
    {
        $sut = $this->createSut();

        // options
        $sut->setOption('föööö', 'trääääää');
        self::assertEquals('trääääää', $sut->getOptions()['föööö']);
    }

    public function testGetOptions(): void
    {
        $sut = $this->createSut();

        $options = $sut->getOptions(['type' => 'xxx']);
        self::assertEquals('bar', $options['type']);
    }

    public function testGetData(): void
    {
        $activity = $this->createMock(Activity::class);
        $activity->method('getId')->willReturn(42);

        $project = $this->createMock(Project::class);
        $project->method('getId')->willReturn(4711);

        $repository = $this->createStub(TimesheetRepository::class);

        $expectedKeys = [
            'begin', 'end', 'dateYear', 'thisMonth', 'lastWeekInYear', 'lastWeekInLastYear', 'day', 'week', 'month', 'year'
        ];

        $sut = new PaginatedWorkingTimeChart($repository);

        $sut->setUser(new User());
        $data = $sut->getData($sut->getOptions());

        self::assertIsArray($data);
        self::assertCount(\count($expectedKeys), $data);
        foreach ($expectedKeys as $key) {
            self::assertArrayHasKey($key, $data);
        }
    }
}
