<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Security;

use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Prevents replay attacks: a valid TOTP code is accepted only once per user.
 *
 * The used codes are remembered until they cannot be valid anymore.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc6238#section-5.2
 */
#[AsDecorator(decorates: 'scheb_two_factor.security.totp_authenticator')]
final class TotpReplayProtection implements TotpAuthenticatorInterface
{
    /**
     * Fallback period (in seconds), if the user has no TOTP configuration.
     */
    private const DEFAULT_PERIOD = 30;
    /**
     * Additional lifetime (in seconds) of the cache entries, to be safe against clock issues.
     */
    private const CLOCK_DRIFT = 30;

    public function __construct(
        #[AutowireDecorated]
        private readonly TotpAuthenticatorInterface $inner,
        #[Autowire(service: 'cache.totp')]
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'scheb_two_factor.totp.leeway')]
        private readonly int $leeway,
    ) {
    }

    public function checkCode(TwoFactorInterface $user, #[\SensitiveParameter] string $code): bool
    {
        if (!$this->inner->checkCode($user, $code)) {
            return false;
        }

        if ($this->isReplayedCode($user, $code)) {
            $this->logger->warning('TOTP login failed: code was already used');

            return false;
        }

        return true;
    }

    public function getQRContent(TwoFactorInterface $user): string
    {
        return $this->inner->getQRContent($user);
    }

    public function generateSecret(): string
    {
        return $this->inner->generateSecret();
    }

    private function isReplayedCode(TwoFactorInterface $user, #[\SensitiveParameter] string $code): bool
    {
        // same normalization as the decorated authenticator, "123 456" and "123456" are the same code
        $code = preg_replace('/\s+/', '', $code) ?? $code;

        $period = $user->getTotpAuthenticationConfiguration()?->getPeriod() ?? self::DEFAULT_PERIOD;
        // a code is accepted from "start of its period - leeway" until "end of its period + leeway"
        $lifetime = $period + (2 * $this->leeway) + self::CLOCK_DRIFT;

        $key = 'totp_' . hash('sha256', $user->getTotpAuthenticationUsername() . "\0" . $code);

        $isNew = false;
        // get() is locked, so concurrent requests with the same code cannot both be accepted
        $this->cache->get($key, static function (ItemInterface $item) use (&$isNew, $lifetime): bool {
            $isNew = true;
            $item->expiresAfter($lifetime);

            return true;
        }, 0);

        return !$isNew;
    }
}
