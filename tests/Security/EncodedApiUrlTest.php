<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Security;

use App\DataFixtures\UserFixtures;
use App\Entity\User;
use App\Tests\Controller\AbstractControllerBaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The router decodes the path before matching, e.g. "/%61pi/ping" is dispatched to "/api/ping".
 * The firewall selection must treat these URLs exactly like the plain API URLs.
 *
 * @see \App\Tests\Controller\ApiSessionCsrfTest for the CSRF protection of encoded URLs
 */
#[Group('integration')]
class EncodedApiUrlTest extends AbstractControllerBaseTestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getPingUrls(): iterable
    {
        yield 'plain' => ['/api/ping'];
        yield 'encoded first character' => ['/%61pi/ping'];
        yield 'encoded prefix' => ['/%61%70%69/ping'];
        yield 'encoded slash' => ['/api%2Fping'];
    }

    #[DataProvider('getPingUrls')]
    public function testAccessTokenIsAccepted(string $url): void
    {
        $client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . UserFixtures::DEFAULT_API_TOKEN . '_user']);
        $client->request('GET', $url);

        self::assertEquals(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        self::assertEquals('{"message":"pong"}', $client->getResponse()->getContent());
    }

    #[DataProvider('getPingUrls')]
    public function testInvalidAccessTokenIsRejected(string $url): void
    {
        $client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer foo']);
        $client->request('GET', $url);

        self::assertEquals(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    #[DataProvider('getPingUrls')]
    public function testDeprecatedApiPasswordIsRejected(string $url): void
    {
        // this was supported in v2, we keep the test to make sure it doesn't come back with a wrong merge
        $client = self::createClient([], [
            'HTTP_X_AUTH_USER' => UserFixtures::USERNAME_USER,
            'HTTP_X_AUTH_TOKEN' => UserFixtures::DEFAULT_API_TOKEN,
        ]);
        $client->request('GET', $url);

        self::assertEquals(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    /**
     * Without a session the stateless API firewall answers, instead of redirecting to the login form.
     */
    #[DataProvider('getPingUrls')]
    public function testAnonymousRequestIsRejected(string $url): void
    {
        $client = self::createClient();
        $client->request('GET', $url);

        self::assertEquals(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    #[DataProvider('getPingUrls')]
    public function testSessionIsAccepted(string $url): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $client->request('GET', $url);

        self::assertEquals(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        self::assertEquals('{"message":"pong"}', $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getDocumentationUrls(): iterable
    {
        yield 'plain' => ['/api/doc'];
        yield 'encoded prefix' => ['/%61pi/doc'];
        yield 'encoded documentation' => ['/api/%64oc'];
    }

    /**
     * The API documentation is not part of the API firewall, it is only available with a session.
     */
    #[DataProvider('getDocumentationUrls')]
    public function testDocumentationRedirectsToLogin(string $url): void
    {
        $client = self::createClient();
        $client->request('GET', $url);

        self::assertTrue($client->getResponse()->isRedirect(), $url . ' must redirect to the login');
    }

    #[DataProvider('getDocumentationUrls')]
    public function testDocumentationIsAvailableWithSession(string $url): void
    {
        $client = $this->getClientForAuthenticatedUser(User::ROLE_USER);
        $client->request('GET', $url);

        self::assertEquals(Response::HTTP_OK, $client->getResponse()->getStatusCode());
    }
}
