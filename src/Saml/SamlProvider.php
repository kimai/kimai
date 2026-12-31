<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

use App\Configuration\SamlConfigurationInterface;
use App\Entity\User;
use App\User\ExternalUserSanitizer;
use App\User\UserService;
use App\Validator\ValidationFailedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserProviderInterface;

final class SamlProvider
{
    /**
     * @param UserProviderInterface<User> $userProvider
     */
    public function __construct(
        private readonly UserService $userService,
        private readonly UserProviderInterface $userProvider,
        private readonly SamlConfigurationInterface $configuration,
        private readonly ExternalUserSanitizer $userSanitizer,
        private readonly LoggerInterface $logger
    ) {
    }

    public function findUser(SamlLoginAttributes $token): User
    {
        $user = null;

        try {
            if ($token->getUserIdentifier() !== null) {
                /** @var User $user */
                $user = $this->userProvider->loadUserByIdentifier($token->getUserIdentifier());
            }
        } catch (UserNotFoundException $ex) {
            // this is expected for new users
            $this->logger->debug('User is not existing: ' . $token->getUserIdentifier());
        }

        if (null !== $user && !$this->isSameIdentity($user, (string) $token->getUserIdentifier())) {
            // the database collation (e.g. utf8mb4_unicode_ci) treats different strings as equal,
            // e.g. "admín@example.com" and "admin@example.com": such an account must not be taken over
            $this->logger->warning(
                \sprintf('Rejected SAML login "%s", it does not exactly match the existing user "%s"', $token->getUserIdentifier(), $user->getUserIdentifier())
            );
            throw new AuthenticationException(
                \sprintf('SAML identifier "%s" does not exactly match an existing user', $token->getUserIdentifier())
            );
        }

        try {
            if (null === $user) {
                $user = $this->userService->createNewUser();
                $user->setUserIdentifier($token->getUserIdentifier());
            }
            $this->hydrateUser($user, $token);
            $this->userService->saveUser($user);
        } catch (\Exception $ex) {
            $reason = $ex instanceof ValidationFailedException ? $ex->getViolationsAsString() : $ex->getMessage();
            $this->logger->error(
                \sprintf('Failed creating or hydrating SAML user "%s": %s', $token->getUserIdentifier() ?? '*unknown*', $reason)
            );
            throw new AuthenticationException(
                \sprintf('Failed creating or hydrating user "%s": %s', $token->getUserIdentifier() ?? '*unknown*', $reason)
            );
        }

        return $user;
    }

    /**
     * The user was found by username or email. The database comparison depends on the collation,
     * which ignores accents and handles compatibility forms. Only differences in ASCII case are accepted
     * (strcasecmp() is locale-independent since PHP 8.2), any other difference is a different identity.
     */
    private function isSameIdentity(User $user, string $identifier): bool
    {
        foreach ([$user->getUserIdentifier(), $user->getEmail()] as $value) {
            if ($value !== null && $value !== '' && strcasecmp($value, $identifier) === 0) {
                return true;
            }
        }

        return false;
    }

    private function hydrateUser(User $user, SamlLoginAttributes $token): void
    {
        $previousEmail = $user->getId() !== null ? $user->getEmail() : null;

        $groupAttribute = $this->configuration->getRolesAttribute();
        $groupMapping = $this->configuration->getRolesMapping();

        // identity providers often omit an attribute without values: a user that was removed from all groups
        // would keep the roles forever, therefore a missing attribute can be handled like an empty one
        // TODO 3.0 remove method_exists()
        $resetOnMissingAttribute = method_exists($this->configuration, 'isRolesResetOnMissingAttribute') && $this->configuration->isRolesResetOnMissingAttribute();

        // extract user roles from a special saml attribute
        if (!empty($groupAttribute) && ($token->hasAttribute($groupAttribute) || $resetOnMissingAttribute)) {
            $groupMap = [];
            foreach ($groupMapping as $mapping) {
                $field = $mapping['kimai'];
                $attribute = $mapping['saml'];
                $groupMap[$attribute] = $field;
            }

            $roles = [];
            $samlGroups = $token->hasAttribute($groupAttribute) ? $token->getAttribute($groupAttribute) : [];
            foreach ($samlGroups as $groupName) {
                if (\array_key_exists($groupName, $groupMap)) {
                    $roles[] = $groupMap[$groupName];
                }
            }
            if ($this->configuration->isRolesResetOnLogin()) {
                $user->setRoles($roles);
            } else {
                foreach ($roles as $role) {
                    $user->addRole($role);
                }
            }
        }

        $mappingConfig = $this->configuration->getAttributeMapping();

        foreach ($mappingConfig as $mapping) {
            $field = $mapping['kimai'];
            $attribute = $mapping['saml'];
            $value = $this->getPropertyValue($token, $attribute);
            if ($value === null) {
                continue;
            }
            $setter = 'set' . ucfirst($field);
            if (!method_exists($user, $setter)) {
                throw new \RuntimeException('Invalid SAML mapping field: ' . $field);
            }

            if (!$user->isExternalMappingAllowed($setter)) {
                // the identity provider must never define e.g. local credentials or the authentication type
                $this->logger->warning('Ignoring forbidden SAML mapping field: ' . $field);
            } else {
                $user->$setter($value);
            }
        }

        if ($user->getId() === null) {
            $user->setUnusablePassword();
        }

        $user->setUserIdentifier($token->getUserIdentifier());
        // switching from another authentication invalidates the local password (see User::setAuth())
        $user->setAuth(User::AUTH_SAML);

        // a broken attribute mapping must not prevent the login
        $this->userSanitizer->sanitize($user);
        if ($previousEmail !== null) {
            $this->userSanitizer->sanitizeEmail($user, $previousEmail);
        }
    }

    private function getPropertyValue(SamlLoginAttributes $token, $attribute): ?string
    {
        $results = [];
        $attributes = $token->getAttributes();

        $parts = explode(' ', $attribute);
        foreach ($parts as $part) {
            if (empty(trim($part))) {
                continue;
            }
            if ($part[0] === '$') {
                $key = substr($part, 1);
                $optional = false;
                if ($key[0] === '$') {
                    $key = substr($key, 1);
                    $optional = true;
                }
                if (!$optional && !\array_key_exists($key, $attributes)) {
                    throw new \RuntimeException('Missing SAML attribute in response: ' . $key);
                }

                if (\array_key_exists($key, $attributes) && \is_array($attributes[$key]) && isset($attributes[$key][0])) {
                    $results[] = $attributes[$key][0];
                }
            } else {
                $results[] = $part;
            }
        }

        if ($results !== []) {
            return implode(' ', $results); // @phpstan-ignore argument.type
        }

        return null;
    }
}
