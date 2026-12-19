<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Controller;

use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Regression tests for CSRF on API requests, which are authenticated by the browser session.
 *
 * Every test issues the request as the victim themselves, so authorization is deliberately not
 * the subject here: the requests are legitimate for that user, they are just not intentional.
 */
#[Group('integration')]
class ApiSessionCsrfTest extends AbstractControllerBaseTestCase
{
    /**
     * @return array<string, string|array<string>>
     */
    private function getForgedUser(): array
    {
        return [
            'username' => 'attacker-admin',
            'email' => 'attacker@example.com',
            'language' => 'en',
            'timezone' => 'UTC',
            'plainPassword' => 'AttackerPassword123!',
            'roles' => ['ROLE_SUPER_ADMIN'],
            'enabled' => '1',
        ];
    }

    private function assertForgedUserExists(bool $expected): void
    {
        $this->getEntityManager()->clear();
        $count = $this->getEntityManager()->getRepository(User::class)->count(['username' => 'attacker-admin']);

        self::assertSame($expected ? 1 : 0, $count);
    }

    /**
     * @return iterable<string, array{0: array<string, string>}>
     */
    public static function getForgedHeaders(): iterable
    {
        yield 'HTML form over HTTP' => [[]];
        yield 'HTML form from other subdomain' => [['HTTP_SEC_FETCH_SITE' => 'same-site']];
        yield 'HTML form from other domain' => [['HTTP_SEC_FETCH_SITE' => 'cross-site']];
        yield 'custom header does not override fetch metadata' => [['HTTP_SEC_FETCH_SITE' => 'same-site', 'HTTP_X_REQUESTED_WITH' => 'Kimai']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('getForgedHeaders')]
    public function testForgedFormPostIsRejected(array $server): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $client->request('POST', '/api/users', $this->getForgedUser(), [], $server);

        self::assertEquals(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertForgedUserExists(false);
    }

    /**
     * @return iterable<string, array{0: array<string, string>}>
     */
    public static function getFrontendHeaders(): iterable
    {
        yield 'same-origin' => [['HTTP_SEC_FETCH_SITE' => 'same-origin']];
        yield 'X-Requested-With over HTTP' => [['HTTP_X_REQUESTED_WITH' => 'Kimai']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('getFrontendHeaders')]
    public function testFrontendRequestIsAccepted(array $server): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $client->request('POST', '/api/users', $this->getForgedUser(), [], $server);

        self::assertEquals(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $this->assertForgedUserExists(true);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getEncodedApiUrls(): iterable
    {
        yield 'encoded first character' => ['/%61pi/users'];
        yield 'encoded prefix' => ['/%61%70%69/users'];
        yield 'encoded slash' => ['/api%2Fusers'];
    }

    /**
     * The router decodes the path before matching, so the check must not be bypassed with percent-encoding.
     */
    #[DataProvider('getEncodedApiUrls')]
    public function testForgedFormPostWithEncodedUrlIsRejected(string $url): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $client->request('POST', $url, $this->getForgedUser());

        self::assertEquals(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertForgedUserExists(false);
    }

    public function testTeamMemberCannotBeAddedByForgedRequest(): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_SUPER_ADMIN);
        $client->request('POST', '/api/teams/1/members/1', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-site']);

        self::assertEquals(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
    }
}
