<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Creates a dedicated Twig environment for user supplied templates (invoices and exports).
 *
 * The environment is a copy of the application environment, with the same loader, extensions and globals.
 * It is only used by the TemplateSandbox, which sandboxes it permanently.
 */
final class TwigSandboxCompilerPass implements CompilerPassInterface
{
    public const ENVIRONMENT = 'kimai.twig.sandbox.environment';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('twig')) {
            return;
        }

        $definition = clone $container->getDefinition('twig');
        $definition->clearTags();
        $definition->setPublic(false);

        $container->setDefinition(self::ENVIRONMENT, $definition);
    }
}
