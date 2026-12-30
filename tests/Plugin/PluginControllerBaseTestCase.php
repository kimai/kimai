<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Plugin;

use App\Tests\Controller\AbstractControllerBaseTestCase;

/**
 * Base class for controller tests of plugins.
 */
abstract class PluginControllerBaseTestCase extends AbstractControllerBaseTestCase
{
    use PluginKernelTrait;
}
