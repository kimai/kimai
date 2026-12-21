<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Repository;

use App\DataFixtures\UserFixtures;
use App\Entity\AccessToken;
use App\Entity\User;
use App\Repository\AccessTokenRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

#[CoversClass(AccessTokenRepository::class)]
#[Group('integration')]
class AccessTokenRepositoryTest extends AbstractRepositoryTestCase
{
    private function getRepository(): AccessTokenRepository
    {
        $repository = $this->getEntityManager()->getRepository(AccessToken::class);
        self::assertInstanceOf(AccessTokenRepository::class, $repository);

        return $repository;
    }

    private function getUser(): User
    {
        $user = $this->getEntityManager()->getRepository(User::class)->findOneBy(['username' => UserFixtures::USERNAME_USER]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    public function testFindByTokenUsesHash(): void
    {
        $repository = $this->getRepository();
        $plainToken = UserFixtures::DEFAULT_API_TOKEN . '_user';

        $token = $repository->findByToken($plainToken);
        self::assertInstanceOf(AccessToken::class, $token);
        self::assertSame(AccessToken::hashToken($plainToken), $token->getTokenHash());
        self::assertSame(UserFixtures::USERNAME_USER, $token->getUser()->getUserIdentifier());

        // the stored hash itself must not be usable as token
        self::assertNull($repository->findByToken($token->getTokenHash()));
        self::assertNull($repository->findByToken('unknown-token'));
    }

    public function testSaveFindAndDelete(): void
    {
        $repository = $this->getRepository();
        $user = $this->getUser();
        $before = \count($repository->findForUser($user));

        $plainToken = AccessToken::generateToken();
        $token = new AccessToken($user, $plainToken);
        $token->setName('Repository test');
        $repository->saveAccessToken($token);
        self::assertNotNull($token->getId());

        $tokens = $repository->findForUser($user);
        self::assertCount($before + 1, $tokens);
        self::assertSame($token->getId(), $repository->findByToken($plainToken)?->getId());

        $repository->deleteAccessToken($token);
        self::assertCount($before, $repository->findForUser($user));
        self::assertNull($repository->findByToken($plainToken));
    }
}
