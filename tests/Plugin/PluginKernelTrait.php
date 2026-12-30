<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Plugin;

use App\Plugin\PluginInterface;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Boots a kernel with the plugin, to which the test belongs.
 *
 * Controller tests should extend PluginControllerBaseTestCase or PluginAPIControllerBaseTestCase.
 * Use this trait directly for all other tests, which extend a KernelTestCase based class.
 */
trait PluginKernelTrait
{
    /**
     * Detects the plugin by the namespace of the test: KimaiPlugin\DemoBundle\Tests\* => KimaiPlugin\DemoBundle\DemoBundle
     *
     * @return class-string<PluginInterface&BundleInterface>
     */
    protected static function getPluginClass(): string
    {
        $parts = explode('\\', static::class);
        $class = \sprintf('KimaiPlugin\%1$s\%1$s', $parts[1] ?? '');

        if ($parts[0] !== 'KimaiPlugin' || !is_a($class, PluginInterface::class, true) || !is_a($class, BundleInterface::class, true)) {
            throw new \LogicException(\sprintf('Could not detect the plugin for "%s", overwrite getPluginClass()', static::class));
        }

        return $class;
    }

    /**
     * @param array<mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new PluginKernel(static::getPluginClass());
    }
}
