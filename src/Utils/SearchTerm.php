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
    private bool $hasSearchTerm = false;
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
            if ($part->getField() === null) {
                $this->hasSearchTerm = true;
            }
            $this->parts[] = $part;
        }
    }

    /**
     * Internal fields (like User::PREFERENCE_PASSWORD_RESET) start with "_" and may never be searched.
     *
     * Field names are restricted to ASCII, because the database collation treats some
     * Unicode characters as equal to their ASCII counterpart: "＿＿name" would match "__name".
     */
    private function isAllowedFieldName(string $field): bool
    {
        if (str_starts_with($field, '_')) {
            return false;
        }

        return preg_match('/^[a-zA-Z0-9_.\-]+$/', $field) === 1;
    }

    /**
     * @return SearchTermPart[]
     */
    public function getParts(): array
    {
        return $this->parts;
    }

    public function hasSearchTerm(): bool
    {
        return $this->hasSearchTerm;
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
