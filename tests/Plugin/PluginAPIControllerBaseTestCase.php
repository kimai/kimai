<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Plugin;

use App\Tests\API\APIControllerBaseTestCase;

/**
 * Base class for API controller tests of plugins.
 */
abstract class PluginAPIControllerBaseTestCase extends APIControllerBaseTestCase
{
    use PluginKernelTrait;
}
