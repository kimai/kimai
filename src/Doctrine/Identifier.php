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

    public static function isValid(mixed $id): bool
    {
        if (\is_int($id)) {
            return $id > 0 && $id <= self::MAX;
        }

        if (!\is_string($id) || $id === '' || \strlen($id) > 10 || !ctype_digit($id)) {
            return false;
        }

        $id = (int) $id;

        return $id > 0 && $id <= self::MAX;
    }

    /**
     * Returns true for numeric strings that cannot be an entity ID, because they are out of range.
     */
    public static function isOutOfRange(string $value): bool
    {
        return $value !== '' && ctype_digit($value) && (\strlen($value) > 10 || (int) $value > self::MAX);
    }
}
