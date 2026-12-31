<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Configuration;

final class SamlConfiguration implements SamlConfigurationInterface
{
    public function __construct(private readonly SystemConfiguration $configuration)
    {
    }

    public function isActivated(): bool
    {
        return $this->configuration->isSamlActive();
    }

    public function getTitle(): string
    {
        return $this->configuration->getSamlTitle();
    }

    public function getProvider(): string
    {
        return $this->configuration->getSamlProvider();
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function getAttributeMapping(): array
    {
        return $this->configuration->getSamlAttributeMapping();
    }

    public function getRolesAttribute(): ?string
    {
        return $this->configuration->getSamlRolesAttribute();
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function getRolesMapping(): array
    {
        return $this->configuration->getSamlRolesMapping();
    }

    public function isRolesResetOnLogin(): bool
    {
        return $this->configuration->isSamlRolesResetOnLogin();
    }

    public function getConnection(): array
    {
        return $this->configuration->getSamlConnection();
    }

    public function cleanupLongRelayState(): bool
    {
        return (bool) $this->configuration->find('saml.connection.cleanupLongRelayState');
    }

    public function getUsernameAttribute(): ?string
    {
        return $this->configuration->find('saml.usernameAttribute'); // @phpstan-ignore return.type
    }

    public function isRolesResetOnMissingAttribute(): bool
    {
        return (bool) $this->configuration->find('saml.roles.resetOnMissingAttribute');
    }

    public function isRememberMe(): bool
    {
        $rememberMe = $this->configuration->find('saml.rememberMe');

        return $rememberMe === null || (bool) $rememberMe;
    }
}
