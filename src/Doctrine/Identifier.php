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
 * Values outside of that range cannot be an entity ID. MySQL silently returns "no result"
 * when queried with such a value, other databases (like PostgreSQL) raise an error.
 */
final class Identifier
{
    public const int MAX = 2147483647;

    /**
     * Route requirement for entity IDs: digits in the range 0 to MAX (leading zeros allowed).
     *
     * Requests with a value out of range do not match the route and result in a 404,
     * without querying the database.
     */
    public const string ROUTE_REQUIREMENT = '0*(?:\\d{1,9}|1\\d{9}|20\\d{8}|21[0-3]\\d{7}|214[0-6]\\d{6}|2147[0-3]\\d{5}|21474[0-7]\\d{4}|214748[0-2]\\d{3}|2147483[0-5]\\d{2}|21474836[0-3]\\d|214748364[0-7])';

    /**
     * Returns true for positive integers (or digit strings) within the range of the ID column.
     *
     * Use it before querying with an ID that comes from user input.
     */
    public static function isValid(mixed $id): bool
    {
        if (\is_string($id) && ctype_digit($id)) {
            // too long digit strings are cast to PHP_INT_MAX
            $id = (int) $id;
        }

        return \is_int($id) && $id > 0 && $id <= self::MAX;
    }

    /**
     * Removes duplicates and every value that is not a valid ID.
     *
     * @param array<mixed> $ids
     * @return list<int|string>
     */
    public static function filterValid(array $ids): array
    {
        $valid = [];
        foreach ($ids as $id) {
            if ((\is_int($id) || \is_string($id)) && self::isValid($id)) {
                $valid[(string) $id] = $id;
            }
        }

        return array_values($valid);
    }
}
