<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Security;

use App\API\DashboardController;
use App\API\FavoritesController;
use App\API\TeamController as ApiTeamController;
use App\Controller\ProfileController;
use App\Controller\TeamController;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Remembered sessions (remember-me cookie) are not fully authenticated, but can use the API.
 * Routes which can cause far-reaching damage must require a full login, which is checked here
 * to make sure that new routes do not forget the #[IsGranted('IS_AUTHENTICATED_FULLY')] attribute.
 */
#[Group('integration')]
class FullAuthenticationRoutesTest extends KernelTestCase
{
    /**
     * Used by the frontend on pages which do not require a full login.
     */
    private const API_DELETE_EXCEPTIONS = [
        FavoritesController::class,
        DashboardController::class,
    ];

    /**
     * Single routes of controllers, which otherwise require a full login for DELETE.
     */
    private const API_DELETE_ROUTE_EXCEPTIONS = [
        'delete_customer_comment',
        'delete_project_comment',
    ];

    /**
     * Team related routes in the UI, which create or modify teams and their assignments.
     */
    private const UI_TEAM_ROUTES = [
        'admin_team_create',
        'team_duplicate',
        'admin_team_edit',
        'admin_team_member',
        'customer_team_create',
        'admin_customer_permissions',
        'project_team_create',
        'admin_project_permissions',
        'activity_team_create',
        'admin_activity_permissions',
        'user_profile_teams',
    ];

    /**
     * Profile routes, which can be used with a remembered session.
     */
    private const UI_PROFILE_ROUTE_EXCEPTIONS = [
        'user_profile_preferences',
    ];

    /**
     * Delete routes in the UI, which can be used with a remembered session: these only reset the table settings of the current user.
     */
    private const UI_DELETE_ROUTE_EXCEPTIONS = [
        'bookmark_delete',
    ];

    public function testApiDeleteRoutesRequireFullAuthentication(): void
    {
        $routes = $this->getRoutes(function (string $class, Route $route, string $name): bool {
            return str_starts_with($class, 'App\\API\\')
                && \in_array('DELETE', $route->getMethods(), true)
                && !\in_array($class, self::API_DELETE_EXCEPTIONS, true)
                && !\in_array($name, self::API_DELETE_ROUTE_EXCEPTIONS, true);
        });

        self::assertGreaterThan(15, \count($routes));
        $this->assertRoutesRequireFullAuthentication($routes);
    }

    public function testApiDeleteExceptionsDoNotRequireFullAuthentication(): void
    {
        $routes = $this->getRoutes(function (string $class, Route $route, string $name): bool {
            return (\in_array($class, self::API_DELETE_EXCEPTIONS, true) || \in_array($name, self::API_DELETE_ROUTE_EXCEPTIONS, true))
                && \in_array('DELETE', $route->getMethods(), true);
        });

        self::assertCount(4, $routes);
        foreach ($routes as $name => $controller) {
            self::assertFalse($this->requiresFullAuthentication($controller), \sprintf('Route "%s" is used by the frontend with remembered sessions', $name));
        }
    }

    public function testApiTeamWriteRoutesRequireFullAuthentication(): void
    {
        $routes = $this->getRoutes(function (string $class, Route $route): bool {
            return $class === ApiTeamController::class
                && \count(array_intersect(['POST', 'PATCH', 'PUT', 'DELETE'], $route->getMethods())) > 0;
        });

        self::assertCount(11, $routes);
        $this->assertRoutesRequireFullAuthentication($routes);
    }

    public function testUiDeleteRoutesRequireFullAuthentication(): void
    {
        // the controller includes the method name, which finds routes like "doctor_flush_log" (deleteLogfileAction) as well
        $routes = $this->getRoutes(function (string $class, Route $route, string $name): bool {
            $controller = $route->getDefault('_controller');

            return str_starts_with($class, 'App\\Controller\\')
                && (str_contains($name, 'delete') || (\is_string($controller) && stripos($controller, 'delete') !== false))
                && !\in_array($name, self::UI_DELETE_ROUTE_EXCEPTIONS, true);
        });

        $expected = [
            'admin_activity_delete',
            'admin_customer_delete',
            'admin_project_delete',
            'admin_timesheet_multi_delete',
            'admin_user_delete',
            'doctor_flush_log',
            'tags_multi_delete',
            'timesheet_multi_delete',
        ];
        // new delete routes are found automatically, but the known ones must not be lost (e.g. by renaming them)
        self::assertEmpty(array_diff($expected, array_keys($routes)));
        $this->assertRoutesRequireFullAuthentication($routes);
    }

    public function testUiTeamRoutesRequireFullAuthentication(): void
    {
        $routes = $this->getRoutes(function (string $class, Route $route): bool {
            return $class === TeamController::class && \in_array('POST', $route->getMethods(), true);
        });

        // make sure that new team routes are added to the list
        foreach (array_keys($routes) as $name) {
            self::assertContains($name, self::UI_TEAM_ROUTES);
        }

        $routes = $this->getRoutes(function (string $class, Route $route, string $name): bool {
            return \in_array($name, self::UI_TEAM_ROUTES, true);
        });

        self::assertCount(\count(self::UI_TEAM_ROUTES), $routes);
        $this->assertRoutesRequireFullAuthentication($routes);
    }

    public function testUiProfileRoutesRequireFullAuthentication(): void
    {
        $routes = $this->getRoutes(function (string $class, Route $route, string $name): bool {
            return $class === ProfileController::class
                && \in_array('POST', $route->getMethods(), true)
                && !\in_array($name, self::UI_PROFILE_ROUTE_EXCEPTIONS, true);
        });

        self::assertArrayHasKey('user_profile_edit', $routes);
        self::assertCount(9, $routes);
        $this->assertRoutesRequireFullAuthentication($routes);
    }

    /**
     * @param callable(class-string, Route, string): bool $filter
     * @return array<string, string> route name => controller
     */
    private function getRoutes(callable $filter): array
    {
        /** @var RouterInterface $router */
        $router = self::getContainer()->get('router');

        $routes = [];
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $controller = $route->getDefault('_controller');
            if (!\is_string($controller) || !str_contains($controller, '::')) {
                continue;
            }
            $class = explode('::', $controller)[0];
            if (!str_starts_with($class, 'App\\') || !class_exists($class)) {
                continue;
            }
            if ($filter($class, $route, $name)) {
                $routes[$name] = $controller;
            }
        }

        return $routes;
    }

    /**
     * @param array<string, string> $routes
     */
    private function assertRoutesRequireFullAuthentication(array $routes): void
    {
        $missing = [];
        foreach ($routes as $name => $controller) {
            if (!$this->requiresFullAuthentication($controller)) {
                $missing[] = $name . ' (' . $controller . ')';
            }
        }

        self::assertEmpty($missing, 'Routes without #[IsGranted(\'IS_AUTHENTICATED_FULLY\')]: ' . implode(', ', $missing));
    }

    private function requiresFullAuthentication(string $controller): bool
    {
        $method = \ReflectionMethod::createFromMethodName($controller);

        $attributes = array_merge(
            $method->getDeclaringClass()->getAttributes(IsGranted::class),
            $method->getAttributes(IsGranted::class)
        );

        foreach ($attributes as $attribute) {
            if ($attribute->newInstance()->attribute === 'IS_AUTHENTICATED_FULLY') {
                return true;
            }
        }

        return false;
    }
}
