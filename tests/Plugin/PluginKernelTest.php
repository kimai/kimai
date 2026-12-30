<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Plugin;

use App\Kernel;
use App\Tests\Plugin\Fixtures\TestBundle\TestBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

#[CoversClass(Kernel::class)]
class PluginKernelTest extends KernelTestCase
{
    use PluginKernelTrait;

    /**
     * @return class-string<TestBundle>
     */
    protected static function getPluginClass(): string
    {
        return TestBundle::class;
    }

    public function testPluginIsLoaded(): void
    {
        $kernel = self::bootKernel();

        self::assertInstanceOf(PluginKernel::class, $kernel);
        self::assertInstanceOf(TestBundle::class, $kernel->getBundle('TestBundle'));

        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertSame('/test-bundle', $router->generate('test_bundle'));
    }

    public function testUnknownPluginThrows(): void
    {
        $test = new class('test') extends KernelTestCase {
            use PluginKernelTrait {
                getPluginClass as public;
            }
        };

        // does not belong to a plugin
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('overwrite getPluginClass()');

        $test::getPluginClass();
    }

    public function testPluginIsNotLoadedByDefault(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();

        self::assertArrayNotHasKey('TestBundle', $kernel->getBundles());
        self::assertNotSame($kernel->getCacheDir(), self::createKernel()->getCacheDir());
    }
}
