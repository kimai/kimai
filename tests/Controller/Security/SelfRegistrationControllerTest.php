<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller\Security;

use App\Tests\Controller\AbstractControllerBaseTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class SelfRegistrationControllerTest extends AbstractControllerBaseTestCase
{
    private function assertRegisterActionWithFeature(string $route, bool $active = false): void
    {
        $client = self::createClient();
        $this->setSystemConfiguration('user.registration', $active);
        $this->request($client, $route);
        $this->assertRouteNotFound($client);
    }

    public function testRegisterWithDeactivatedFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/');
    }

    public function testCheckEmailWithDeactivatedFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/check-email');
    }

    public function testConfirmWithDeactivatedFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/confirm/123123');
    }

    public function testConfirmedWithDeactivatedFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/confirmed');
    }

    public function testRegisterAccountPageIsNotRenderedWithEnabledFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/', true);
    }

    public function testCheckEmailWithEnabledFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/check-email', true);
    }

    public function testConfirmedWithEnabledFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/confirmed', true);
    }

    public function testConfirmWithEnabledFeature(): void
    {
        $this->assertRegisterActionWithFeature('/register/confirm/123123', true);
    }
}
