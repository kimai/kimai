<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Utils;

final class SearchTerm
{
    private string $originalTerm;
    private string $term;
    /**
     * @var SearchTermPart[]
     */
    private array $parts = [];

    public function __construct(string $searchTerm)
    {
        $this->originalTerm = $searchTerm;
        $terms = preg_split('/\s+/', trim($searchTerm), -1, PREG_SPLIT_NO_EMPTY);
        if (!\is_array($terms)) {
            $terms = [];
        }
        $finalTerm = [];

        foreach ($terms as $term) {
            $part = new SearchTermPart($term);
            $field = $part->getField();
            if ($field === null) {
                $finalTerm[] = $part->getTerm();
            } elseif (!$this->isAllowedFieldName($field)) {
                continue;
            }
            $this->parts[] = $part;
        }

        $this->term = implode(' ', $finalTerm);
    }

    /**
     * Internal fields (like User::PREFERENCE_PASSWORD_RESET) start with "__" and may never be searched.
     *
     * Field names are restricted to ASCII, because the database collation treats some
     * Unicode characters as equal to their ASCII counterpart: "＿＿name" would match "__name".
     */
    private function isAllowedFieldName(string $field): bool
    {
        if (str_starts_with($field, '__')) {
            return false;
        }

        return preg_match('/^[a-zA-Z0-9_.\-]+$/', $field) === 1;
    }

    /**
     * @deprecated since 2.34.0
     */
    public function hasSearchField(string $name): bool
    {
        @trigger_error('The SearchTerm::hasSearchField() method is deprecated and will be removed with 3.0', E_USER_DEPRECATED);

        foreach ($this->parts as $part) {
            if ($part->getField() === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @deprecated since 2.34.0
     */
    public function getSearchField(string $name): ?string
    {
        @trigger_error('The SearchTerm::getSearchField() method is deprecated and will be removed with 3.0', E_USER_DEPRECATED);

        foreach ($this->parts as $part) {
            if ($part->getField() === $name) {
                return $part->getTerm();
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function getSearchFields(): array
    {
        // TODO deprecated 3.0 - all places that use this method should use the RepositorySearchTrait instead (soft deprecation for plugins)
        $fields = [];
        foreach ($this->parts as $part) {
            if (($field = $part->getField()) !== null) {
                $fields[$field] = $part->getTerm();
            }
        }

        return $fields;
    }

    /**
     * @return SearchTermPart[]
     */
    public function getParts(): array
    {
        return $this->parts;
    }

    public function getSearchTerm(): string
    {
        // TODO deprecated 3.0 - all places that use this method should use the RepositorySearchTrait instead (soft deprecation for plugins)
        return $this->term;
    }

    public function hasSearchTerm(): bool
    {
        // TODO refactor and use the parts and check if any part has an emoty field name
        return $this->term !== '';
    }

    public function getOriginalSearch(): string
    {
        return $this->originalTerm;
    }

    public function __toString(): string
    {
        return $this->originalTerm;
    }
}
