<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * PHPUnit bootstrap file for plugins, which install Kimai as Composer dependency.
 */

// vendor/kimai/kimai/tests/Plugin/ => vendor/
require dirname(__DIR__, 4) . '/autoload.php';

if (isset($_ENV['BOOTSTRAP_RESET_DATABASE']) && (bool) $_ENV['BOOTSTRAP_RESET_DATABASE'] === true) {
    echo 'Re-Installing test database ...' . PHP_EOL;

    // needs its own process, otherwise the error handler of Symfony replaces the one of PHPUnit
    exec(sprintf(
        '%s %s kimai:reset:test --no-interaction --no-cache 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/console.php')
    ), $output, $exitCode);

    if ($exitCode !== 0) {
        throw new \Exception('Failed to setup test database: ' . PHP_EOL . implode(PHP_EOL, $output));
    }

    // vendor/kimai/kimai/tests/Plugin/ => plugin directory
        $config = dirname(__DIR__, 5) . '/migrations/doctrine_migrations.yaml';
    if (!is_file($config)) {
        $config = dirname(__DIR__, 5) . '/Migrations/doctrine_migrations.yaml';
    }

    if (is_file($config)) {
        $output = [];
        exec(sprintf(
            '%s %s doctrine:migrations:migrate --no-interaction --allow-no-migration --configuration=%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/console.php'),
            escapeshellarg($config)
        ), $output, $exitCode);

        if ($exitCode !== 0) {
            throw new \Exception('Failed to setup plugin database: ' . PHP_EOL . implode(PHP_EOL, $output));
        }
    }
}
