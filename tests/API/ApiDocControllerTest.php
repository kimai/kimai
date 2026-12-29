<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\API;

use App\Entity\User;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class ApiDocControllerTest extends AbstractControllerBaseTestCase
{
    public function testIsSecure(): void
    {
        $this->assertUrlIsSecured('/api/doc');
    }

    public function testGetDocs(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $this->assertAccessIsGranted($client, '/api/doc');
        $content = $client->getResponse()->getContent();
        self::assertIsString($content);
        self::assertStringContainsString('<title>Kimai', $content);
        self::assertStringContainsString('{"openapi":"3.0.0"', $content);

        $expectedKeys = ['Actions', 'Activity', 'Dashboard', 'Default', 'Customer', 'Project', 'Tag', 'Team', 'Timesheet', 'User', 'Invoice', 'Export'];
        foreach ($expectedKeys as $expectedKey) {
            self::assertStringContainsString('"tags":["' . $expectedKey . '"]', $content, 'Missing API endpoint: ' . $expectedKey);
        }

        $paths = [
            '/api/actions/timesheet/{id}/{view}/{locale}',
            '/api/actions/activity/{id}/{view}/{locale}',
            '/api/actions/project/{id}/{view}/{locale}',
            '/api/actions/customer/{id}/{view}/{locale}',
            '/api/activities',
            '/api/activities/{id}',
            '/api/activities/{id}/meta',
            '/api/activities/{id}/rates',
            '/api/activities/{id}/rates/{rateId}',
            '/api/config/timesheet',
            '/api/config/colors',
            '/api/customers',
            '/api/customers/{id}',
            '/api/customers/{id}/meta',
            '/api/customers/{id}/rates',
            '/api/customers/{id}/rates/{rateId}',
            '/api/customers/{id}/comments',
            '/api/customers/{id}/comments/{comment}/pin',
            '/api/customers/{id}/comments/{comment}',
            '/api/dashboard/widgets/{widget}',
            '/api/dashboard/widgets',
            '/api/export/{id}',
            '/api/favorites/timesheets',
            '/api/favorites/timesheets/{id}',
            '/api/invoices',
            '/api/invoices/{id}',
            '/api/invoices/{id}/custom-fields',
            '/api/invoices/{id}/download',
            '/api/invoices/documents/{id}',
            '/api/invoices/templates/{id}',
            '/api/projects/{id}/duplicate',
            '/api/projects',
            '/api/projects/{id}',
            '/api/projects/{id}/meta',
            '/api/projects/{id}/rates',
            '/api/projects/{id}/rates/{rateId}',
            '/api/projects/{id}/comments',
            '/api/projects/{id}/comments/{comment}/pin',
            '/api/projects/{id}/comments/{comment}',
            '/api/ping',
            '/api/version',
            '/api/plugins',
            '/api/tags',
            '/api/tags/find',
            '/api/tags/{id}',
            '/api/teams',
            '/api/teams/{id}',
            '/api/teams/{id}/members/{userId}',
            '/api/teams/{id}/customers/{customerId}',
            '/api/teams/{id}/projects/{projectId}',
            '/api/teams/{id}/activities/{activityId}',
            '/api/timesheets',
            '/api/timesheets/{id}',
            '/api/timesheets/recent',
            '/api/timesheets/active',
            '/api/timesheets/{id}/stop',
            '/api/timesheets/{id}/restart',
            '/api/timesheets/{id}/duplicate',
            '/api/timesheets/{id}/export',
            '/api/timesheets/{id}/meta',
            '/api/users',
            '/api/users/{id}',
            '/api/users/me',
            '/api/users/roles/{id}',
            '/api/users/api-token/{id}',
            '/api/users/{id}/preferences',
        ];

        foreach ($paths as $path) {
            self::assertStringContainsString($path, $content, 'Missing API endpoint: ' . $path);
        }

        $security = '"securitySchemes":{"bearer":{"type":"http","description":"API Token","bearerFormat":"KIMAI","scheme":"bearer"}}';
        self::assertStringContainsString($security, $content, 'Missing API endpoint: ' . $path);
    }

    protected function createUrl(string $url): string
    {
        return '/' . ltrim($url, '/');
    }
}
