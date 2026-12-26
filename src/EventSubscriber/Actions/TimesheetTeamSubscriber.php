<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\EventSubscriber\Actions;

use App\Event\PageActionsEvent;

final class TimesheetTeamSubscriber extends AbstractTimesheetSubscriber
{
    public static function getActionName(): string
    {
        return 'timesheet_team';
    }

    public function onActions(PageActionsEvent $event): void
    {
        // the team forms are only accessible with the "other" permissions, use the regular forms for own records
        $this->timesheetActions(
            $event,
            $this->isGranted('edit_other_timesheet') ? 'admin_timesheet_edit' : 'timesheet_edit',
            $this->isGranted('create_other_timesheet') ? 'admin_timesheet_duplicate' : 'timesheet_duplicate'
        );
    }
}
