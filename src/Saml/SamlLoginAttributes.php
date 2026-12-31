<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Saml;

final class SamlLoginAttributes
{
    private array $attributes = [];
    private ?string $userIdentifier = null;
    private ?string $nameId = null;
    private ?string $nameIdFormat = null;

    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function setAttributes(array $attributes): void
    {
        $this->attributes = $attributes;
    }

    public function hasAttribute(string $name): bool
    {
        return \array_key_exists($name, $this->attributes);
    }

    public function getAttribute(string $name): mixed
    {
        if (!\array_key_exists($name, $this->attributes)) {
            throw new \InvalidArgumentException(\sprintf('This SAML login has no "%s" attribute.', $name));
        }

        return $this->attributes[$name];
    }

    public function getUserIdentifier(): ?string
    {
        return $this->userIdentifier;
    }

    public function setUserIdentifier(?string $userIdentifier): void
    {
        $this->userIdentifier = $userIdentifier;
    }

    /**
     * The NameID of the SAML response, which can be different from the user identifier.
     */
    public function getNameId(): ?string
    {
        return $this->nameId;
    }

    public function getNameIdFormat(): ?string
    {
        return $this->nameIdFormat;
    }

    public function setNameId(?string $nameId, ?string $nameIdFormat = null): void
    {
        $this->nameId = $nameId;
        $this->nameIdFormat = $nameIdFormat;
    }
}
