<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\FreeText\FreeTextEvaluationScope;

/**
 * Fill rate and length distribution of the allocation free text (#1571). Counts only.
 */
interface FreeTextFillReaderInterface
{
    /**
     * @return array<string, array{rows: int, null: int, blank: int, filled: int, lengths: array<string, int>}> by group key, sorted
     */
    public function fetch(FreeTextEvaluationScope $scope): array;
}
