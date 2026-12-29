<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class TimesheetMultiUpdate extends Constraint
{
    public const string MISSING_ACTIVITY_ERROR = 'ts-multi-update-84';
    public const string MISSING_PROJECT_ERROR = 'ts-multi-update-85';
    public const string ACTIVITY_PROJECT_MISMATCH_ERROR = 'ts-multi-update-86';
    public const string DISABLED_ACTIVITY_ERROR = 'ts-multi-update-87';
    public const string DISABLED_PROJECT_ERROR = 'ts-multi-update-88';
    public const string DISABLED_CUSTOMER_ERROR = 'ts-multi-update-89';
    public const string HOURLY_RATE_FIXED_RATE = 'ts-multi-update-90';
    public const string LOCKED_PROJECT_ERROR = 'ts-multi-update-91';
    public const string PROJECT_ACCESS_ERROR = 'ts-multi-update-92';
    public const string ACTIVITY_ACCESS_ERROR = 'ts-multi-update-93';

    protected const array ERROR_NAMES = [
        self::MISSING_ACTIVITY_ERROR => 'You need to choose an activity, if the project should be changed.',
        self::MISSING_PROJECT_ERROR => 'A project needs to be selected.',
        self::ACTIVITY_PROJECT_MISMATCH_ERROR => 'Project mismatch: chosen project does not match the activity project.',
        self::DISABLED_ACTIVITY_ERROR => 'Cannot start a disabled activity.',
        self::DISABLED_PROJECT_ERROR => 'Cannot start a disabled project.',
        self::DISABLED_CUSTOMER_ERROR => 'Cannot start a disabled customer.',
        self::HOURLY_RATE_FIXED_RATE => 'Cannot set hourly rate and fixed rate at the same time.',
        self::LOCKED_PROJECT_ERROR => 'The project is locked for the selected times.',
        self::PROJECT_ACCESS_ERROR => 'You are not allowed to use this project.',
        self::ACTIVITY_ACCESS_ERROR => 'You are not allowed to use this activity.',
    ];

    public string $message = 'This form has invalid settings.';

    public function __construct(?string $message = null)
    {
        $this->message = $message ?? $this->message;
        parent::__construct();
    }

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
