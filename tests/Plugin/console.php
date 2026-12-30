<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Replacement for bin/console in plugins, which install Kimai as Composer dependency:
 * bin/console expects the vendor directory inside the Kimai directory.
 */

use App\ConsoleApplication;
use App\Kernel;

// vendor/kimai/kimai/tests/Plugin/ => vendor/
require dirname(__DIR__, 4) . '/autoload.php';

(new ConsoleApplication(new Kernel('test', false)))->run();
