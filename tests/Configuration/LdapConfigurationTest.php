<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Configuration;

use App\Configuration\LdapConfiguration;
use App\Configuration\SystemConfiguration;
use App\Tests\Mocks\SystemConfigurationFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LdapConfiguration::class)]
#[CoversClass(SystemConfiguration::class)]
class LdapConfigurationTest extends TestCase
{
    protected function getSut(array $settings): LdapConfiguration
    {
        $systemConfig = SystemConfigurationFactory::create(new TestConfigLoader([]), ['ldap' => $settings]);

        return new LdapConfiguration($systemConfig);
    }

    protected function getDefaultSettings()
    {
        return [
            'activate' => true,
            'connection' => [
                'host' => '1.2.3.4',
            ],
            'user' => [
                'foo' => 'bar',
            ],
            'role' => [
                'bar' => 'foo',
            ],
        ];
    }

    public function testDefault(): void
    {
        $sut = $this->getSut([]);
        self::assertFalse($sut->isActivated());
        self::assertEquals([], $sut->getUserParameters());
        self::assertEquals([], $sut->getRoleParameters());
        self::assertEquals([], $sut->getConnectionParameters());
    }

    public function testMapping(): void
    {
        $sut = $this->getSut($this->getDefaultSettings());
        self::assertTrue($sut->isActivated());
        self::assertEquals(['foo' => 'bar'], $sut->getUserParameters());
        self::assertEquals(['bar' => 'foo'], $sut->getRoleParameters());
        self::assertEquals(['host' => '1.2.3.4'], $sut->getConnectionParameters());
    }
}
