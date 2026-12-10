<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\FreeText\FreeTextEvaluationScope;

/**
 * EMS radio call signs in the allocation free text (#1571). Counts only; the matched text is never returned.
 */
interface FreeTextCallSignReaderInterface
{
    /**
     * @return array<string, array{rows: int, rows_with_several: int, occurrences: int, date_like: int, separators: array<string, int>, prefixes: array<string, int>}> by group key, sorted
     */
    public function summary(FreeTextEvaluationScope $scope): array;

    /**
     * Occurrences per middle group across the whole scope (the grouping is ignored), without date-like candidates.
     *
     * @return array<int, array{total: int, prefixes: array<string, int>, transport_types: array<string, int>, physician: array<string, int>}> by middle group, ascending
     */
    public function middleGroups(FreeTextEvaluationScope $scope): array;
}
