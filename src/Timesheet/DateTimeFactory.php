<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Timesheet;

use App\Entity\User;
use DateTime;
use DateTimeInterface;
use DateTimeZone;

final class DateTimeFactory
{
    private DateTimeZone $timezone;
    private bool $startOnSunday = false;

    public static function createByUser(User $user): self
    {
        return new DateTimeFactory(new \DateTimeZone($user->getTimezone()), $user->isFirstDayOfWeekSunday());
    }

    public function __construct(?DateTimeZone $timezone = null, bool $startOnSunday = false)
    {
        if (null === $timezone) {
            $timezone = new \DateTimeZone(date_default_timezone_get());
        }
        $this->timezone = $timezone;
        $this->startOnSunday = $startOnSunday;
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->timezone;
    }

    public function getStartOfMonth(DateTimeInterface|string|null $date = null): DateTime
    {
        $date = $this->getDate($date);

        $date = $date->modify('first day of this month');
        $date = $date->setTime(0, 0, 0);

        return $date;
    }

    private function getDate(DateTimeInterface|string|null $date = null): DateTime
    {
        if ($date === null) {
            $date = 'now';
        }

        if (\is_string($date)) {
            return $this->createDateTime($date);
        }

        return $this->createDateTime($date->format('Y-m-d H:i:s'));
    }

    public function getStartOfWeek(DateTimeInterface|string|null $date = null): DateTime
    {
        $date = $this->getDate($date);
        $firstDay = 1;

        if ($this->startOnSunday) {
            $firstDay = 7;

            // if today = sunday => increase week by one
            if ($date->format('N') !== '7') {
                $date = $date->modify('-1 week');
            }
        }

        return $this->createWeekDateTime((int) $date->format('o'), (int) $date->format('W'), $firstDay, 0, 0, 0);
    }

    public function getEndOfWeek(DateTimeInterface|string|null $date = null): DateTime
    {
        $date = $this->getDate($date);
        $lastDay = 7;

        if ($this->startOnSunday) {
            $lastDay = 6;

            // only change when today is not sunday
            if ($date->format('N') === '7') {
                $date = $date->modify('+1 week');
            }
        }

        return $this->createWeekDateTime((int) $date->format('o'), (int) $date->format('W'), $lastDay, 23, 59, 59);
    }

    public function getEndOfMonth(DateTimeInterface|string|null $date = null): DateTime
    {
        $date = $this->getDate($date);
        $date = $date->modify('last day of this month');
        $date = $date->setTime(23, 59, 59);

        return $date;
    }

    private function createWeekDateTime(int $year, int $week, int $day, int $hour, int $minute, int $second): DateTime
    {
        $date = new DateTime('now', $this->getTimezone());
        $date = $date->setISODate($year, $week, $day);
        $date = $date->setTime($hour, $minute, $second);

        return $date;
    }

    public function createDateTime(string $datetime = 'now'): DateTime
    {
        return new DateTime($datetime, $this->getTimezone());
    }

    public function create(string $datetime = 'now'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($datetime, $this->getTimezone());
    }

    public function createDateTimeFromFormat(string $format, ?string $datetime = 'now'): false|DateTime
    {
        return DateTime::createFromFormat($format, $datetime ?? 'now', $this->getTimezone());
    }

    public function createStartOfYear(DateTimeInterface|string|null $date = null): DateTime
    {
        $date = $this->getDate($date);

        return $date->modify('first day of january 00:00:00');
    }

    public function createEndOfYear(DateTimeInterface|string|null $date = null): DateTime
    {
        $date = $this->getDate($date);

        return $date->modify('last day of december 23:59:59');
    }

    /**
     * @deprecated will be removed in 3.0 - use createStartOfYear() instead
     */
    public function createStartOfFinancialYear(?string $financialYear = null): DateTimeInterface
    {
        return $this->createStartOfYear($financialYear);
    }

    /**
     * @deprecated will be removed in 3.0 - use createEndOfYear() instead
     */
    public function createEndOfFinancialYear(DateTimeInterface $financialYear): DateTimeInterface
    {
        return $this->createEndOfYear($financialYear);
    }
}
