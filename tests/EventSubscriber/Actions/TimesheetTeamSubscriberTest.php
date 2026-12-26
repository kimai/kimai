<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\EventSubscriber\Actions;

use App\Entity\Timesheet;
use App\Entity\User;
use App\Event\PageActionsEvent;
use App\EventSubscriber\Actions\TimesheetTeamSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[CoversClass(TimesheetTeamSubscriber::class)]
class TimesheetTeamSubscriberTest extends AbstractActionsSubscriberTestCase
{
    public function testEventName(): void
    {
        $this->assertGetSubscribedEvent(TimesheetTeamSubscriber::class, 'timesheet_team');
    }

    /**
     * @return iterable<string, array{0: array<string>, 1: string, 2: string}>
     */
    public static function getRouteData(): iterable
    {
        yield 'no other permission' => [[], 'timesheet_edit', 'timesheet_duplicate'];
        yield 'view only' => [['view_other_timesheet'], 'timesheet_edit', 'timesheet_duplicate'];
        yield 'edit other' => [['edit_other_timesheet'], 'admin_timesheet_edit', 'timesheet_duplicate'];
        yield 'create other' => [['create_other_timesheet'], 'timesheet_edit', 'admin_timesheet_duplicate'];
        yield 'edit and create other' => [['edit_other_timesheet', 'create_other_timesheet'], 'admin_timesheet_edit', 'admin_timesheet_duplicate'];
    }

    /**
     * @param array<string> $permissions
     */
    #[DataProvider('getRouteData')]
    public function testRoutesDependOnPermissions(array $permissions, string $editRoute, string $duplicateRoute): void
    {
        $timesheet = $this->createMock(Timesheet::class);
        $timesheet->method('getId')->willReturn(1);
        $timesheet->method('isRunning')->willReturn(false);

        $granted = array_merge(['edit', 'duplicate'], $permissions);

        $auth = $this->createMock(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(fn (mixed $attribute): bool => \in_array($attribute, $granted, true));
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnArgument(0);

        $event = new PageActionsEvent(new User(), ['timesheet' => $timesheet], 'timesheet_team', 'index');
        $sut = new TimesheetTeamSubscriber($auth, $router);
        $sut->onActions($event);

        $actions = $event->getActions();
        self::assertSame($editRoute, $actions['edit']['url']);
        self::assertSame($duplicateRoute, $actions['copy']['url']);
    }
}
