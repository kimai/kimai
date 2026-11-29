<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine;

/**
 * Entity IDs are stored as 32-bit integers.
 *
 * MySQL silently returns "no result" when querying with a non-numeric or out-of-range value,
 * PostgreSQL raises an error instead (and aborts the running transaction).
 * Use this check before querying with an ID that comes from user input.
 */
final class Identifier
{
    public const int MAX = 2147483647;

    /**
     * Route requirement for entity IDs: digits in the range 0 to MAX (leading zeros allowed).
     *
     * Requests with a value out of range do not match the route and result in a 404 on every database.
     */
    public const string ROUTE_REQUIREMENT = '0*(?:\\d{1,9}|1\\d{9}|20\\d{8}|21[0-3]\\d{7}|214[0-6]\\d{6}|2147[0-3]\\d{5}|21474[0-7]\\d{4}|214748[0-2]\\d{3}|2147483[0-5]\\d{2}|21474836[0-3]\\d|214748364[0-7])';

    public static function isValid(mixed $id): bool
    {
        if (\is_int($id)) {
            return $id > 0 && $id <= self::MAX;
        }

        if (!\is_string($id) || !ctype_digit($id)) {
            return false;
        }

        return !self::isOutOfRange($id) && (int) $id > 0;
    }

    /**
     * Returns true for integer strings outside the range of the integer ID column.
     *
     * Such values cannot be an entity ID. MySQL finds no row for them, while PostgreSQL raises an error.
     */
    public static function isOutOfRange(string $value): bool
    {
        if (preg_match('/^-?\d+$/', $value) !== 1) {
            return false;
        }

        $negative = str_starts_with($value, '-');
        // leading zeros are allowed by the database, but would exceed the length check
        $digits = ltrim(ltrim($value, '-'), '0');

        // the lower bound of a signed 32-bit integer is -2147483648
        return \strlen($digits) > 10 || (int) $digits > ($negative ? self::MAX + 1 : self::MAX);
    }
}
