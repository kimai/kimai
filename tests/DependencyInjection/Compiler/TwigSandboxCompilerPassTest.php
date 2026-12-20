<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\DependencyInjection\Compiler;

use App\DependencyInjection\Compiler\TwigSandboxCompilerPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Twig\Environment;

#[CoversClass(TwigSandboxCompilerPass::class)]
class TwigSandboxCompilerPassTest extends TestCase
{
    public function testEnvironmentIsCopied(): void
    {
        $twig = new Definition(Environment::class, [new Reference('twig.loader'), ['debug' => true]]);
        $twig->setPublic(true);
        $twig->addTag('container.preload', ['class' => 'Foo']);
        $twig->addMethodCall('addExtension', [new Reference('twig.extension.foo')]);
        $twig->addMethodCall('addGlobal', ['app', new Reference('twig.app_variable')]);

        $container = new ContainerBuilder();
        $container->setDefinition('twig', $twig);

        (new TwigSandboxCompilerPass())->process($container);

        self::assertTrue($container->hasDefinition(TwigSandboxCompilerPass::ENVIRONMENT));
        $sandbox = $container->getDefinition(TwigSandboxCompilerPass::ENVIRONMENT);

        self::assertNotSame($twig, $sandbox);
        self::assertSame(Environment::class, $sandbox->getClass());
        self::assertEquals($twig->getArguments(), $sandbox->getArguments());
        self::assertEquals($twig->getMethodCalls(), $sandbox->getMethodCalls());
        self::assertFalse($sandbox->isPublic());
        self::assertSame([], $sandbox->getTags());

        // the application environment is not changed
        self::assertTrue($twig->isPublic());
        self::assertTrue($twig->hasTag('container.preload'));
        self::assertCount(2, $twig->getMethodCalls());
    }

    public function testWithoutTwig(): void
    {
        $container = new ContainerBuilder();

        (new TwigSandboxCompilerPass())->process($container);

        self::assertFalse($container->hasDefinition(TwigSandboxCompilerPass::ENVIRONMENT));
    }
}
