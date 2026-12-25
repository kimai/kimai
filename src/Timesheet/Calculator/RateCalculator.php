<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Timesheet\Calculator;

use App\Entity\Timesheet;
use App\Timesheet\CalculatorInterface;
use App\Timesheet\RateServiceInterface;

/**
 * Implementation to calculate the rate for a timesheet record.
 */
final class RateCalculator implements CalculatorInterface
{
    /**
     * Fields that influence the rate: the stored internal rate is kept, if none of them changed.
     */
    private const RATE_FIELDS = [
        'begin', 'end', 'duration', 'break',
        'user', 'project', 'activity',
        'hourlyRate', 'fixedRate', 'internalRate', 'rate',
    ];

    public function __construct(private readonly RateServiceInterface $service)
    {
    }

    public function calculate(Timesheet $record, array $changeset): void
    {
        $rate = $this->service->calculate($record);

        $record->setRate($rate->getRate());

        if (!$this->isInternalRateUpToDate($record, $changeset)) {
            $record->setInternalRate($rate->getInternalRate());
        }

        if ($rate->getHourlyRate() !== null) {
            $record->setHourlyRate($rate->getHourlyRate());
        }

        if ($rate->getFixedRate() !== null) {
            $record->setFixedRate($rate->getFixedRate());
        }
    }

    /**
     * The hourly internal rate is not stored with the record, so calculating it again would use the
     * current price instead of the one that was valid when the record was created.
     *
     * @param array<string, array<mixed, mixed>> $changeset
     */
    private function isInternalRateUpToDate(Timesheet $record, array $changeset): bool
    {
        if ($changeset === [] || $record->getInternalRate() === null) {
            return false;
        }

        foreach (self::RATE_FIELDS as $field) {
            if (!\array_key_exists($field, $changeset)) {
                continue;
            }

            [$old, $new] = $changeset[$field];

            // dates are compared by identity, so an unchanged date can be part of the changeset
            if ($old instanceof \DateTimeInterface && $new instanceof \DateTimeInterface && $old->getTimestamp() === $new->getTimestamp()) {
                continue;
            }

            return false;
        }

        return true;
    }

    public function getPriority(): int
    {
        return 300;
    }
}
