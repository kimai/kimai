<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

require __DIR__ . '/../vendor/autoload.php';

if (isset($_ENV['BOOTSTRAP_RESET_DATABASE']) && (bool) $_ENV['BOOTSTRAP_RESET_DATABASE'] === true) {
    echo 'Re-Installing test database ...' . PHP_EOL;

    exec(sprintf(
        'APP_ENV=test php "%s/../bin/console" kimai:reset:test --env=test --no-interaction -vvv',
        __DIR__
    ), $output, $exitCode);

    if ($exitCode !== 0) {
        throw new \Exception('Failed to setup test database: ' . PHP_EOL . implode(PHP_EOL, $output));
    }

    // the reset only creates the Kimai tables, installed plugins need theirs as well
    foreach (glob(__DIR__ . '/../var/plugins/*/{m,M}igrations/doctrine_migrations.yaml', \GLOB_BRACE) ?: [] as $config) {
        $output = [];
        exec(sprintf(
            'APP_ENV=test php "%s/../bin/console" doctrine:migrations:migrate --env=test --no-interaction --allow-no-migration --configuration=%s 2>&1',
            __DIR__,
            escapeshellarg($config)
        ), $output, $exitCode);

        if ($exitCode !== 0) {
            throw new \Exception('Failed to setup plugin database: ' . $config . PHP_EOL . implode(PHP_EOL, $output));
        }
    }
}
