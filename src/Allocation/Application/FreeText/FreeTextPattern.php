<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText;

/**
 * One pattern of the free-text evaluation (#1571): a PostgreSQL regular expression (ARE) that is matched
 * case-insensitively (`~*`) against `allocation.notes`. Umlauts are written as alternatives of both cases
 * (`(ä|Ä)`), because case folding and bracket classes of non-ASCII letters depend on the database locale and
 * encoding.
 */
final readonly class FreeTextPattern
{
    public function __construct(
        public string $key,
        public FreeTextPatternCategory $category,
        public string $description,
        public string $regex,
    ) {
    }
}
