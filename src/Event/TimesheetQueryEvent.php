<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Event;

use App\Repository\Query\TimesheetQuery;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched before the query is passed to the repository, e.g. to add a TimesheetQueryHint.
 *
 * Use TimesheetQuery::getName() to identify where the query is used.
 */
final class TimesheetQueryEvent extends Event
{
    public function __construct(private readonly TimesheetQuery $query)
    {
    }

    public function getQuery(): TimesheetQuery
    {
        return $this->query;
    }
}
