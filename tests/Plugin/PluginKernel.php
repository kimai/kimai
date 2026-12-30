<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Plugin;

use App\Kernel;
use App\Plugin\PluginInterface;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;

/**
 * The regular kernel never loads plugins in the "test" environment.
 * This one loads exactly one plugin, so its routes, services and templates can be tested.
 */
final class PluginKernel extends Kernel
{
    /**
     * @param class-string<PluginInterface&BundleInterface> $pluginClass
     */
    public function __construct(private readonly string $pluginClass)
    {
        parent::__construct('test', false);
    }

    public function getCacheDir(): string
    {
        // the container differs per plugin
        return parent::getCacheDir() . '/plugins/' . str_replace('\\', '_', $this->pluginClass);
    }

    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();
        yield new $this->pluginClass();
    }
}
