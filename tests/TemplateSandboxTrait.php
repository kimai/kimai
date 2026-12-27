<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests;

use App\Twig\TemplateSandbox;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

trait TemplateSandboxTrait
{
    /**
     * The sandbox of the application, which shares loader, extensions and globals with the "twig" service.
     */
    protected function getTemplateSandbox(): TemplateSandbox
    {
        $sandbox = self::getContainer()->get(TemplateSandbox::class);
        self::assertInstanceOf(TemplateSandbox::class, $sandbox);

        return $sandbox;
    }

    /**
     * A sandbox without templates, for tests that do not render.
     */
    protected function createEmptyTemplateSandbox(): TemplateSandbox
    {
        return new TemplateSandbox(new Environment(new ArrayLoader()));
    }
}
