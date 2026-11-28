<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Doctrine\Platform;

/**
 * MySQL and MariaDB tables use the collation "utf8mb4_unicode_ci", which compares strings
 * case- and accent-insensitive ("Élodie" = "ELODIE"), for equality, UNIQUE, GROUP BY and ORDER BY.
 *
 * PostgreSQL gets the same behavior with a nondeterministic ICU collation on every text column.
 * This is the approach recommended by the PostgreSQL documentation (instead of citext).
 * It requires PostgreSQL 18, the first version that supports LIKE with nondeterministic collations.
 *
 * @see https://www.postgresql.org/docs/current/collation.html#COLLATION-NONDETERMINISTIC
 * @see https://www.postgresql.org/docs/current/citext.html
 */
final class PostgreSQLCollation
{
    public const string NAME = 'kimai_unicode_ci';

    public static function getCreateSQL(): string
    {
        return \sprintf("CREATE COLLATION IF NOT EXISTS %s (provider = icu, locale = 'und-u-ks-level1', deterministic = false)", self::NAME);
    }
}
