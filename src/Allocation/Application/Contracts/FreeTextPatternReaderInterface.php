<?php

declare(strict_types=1);

namespace App\Allocation\Application\Contracts;

use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextPattern;

/**
 * Number of filled free texts that match each pattern (#1571). Counts only.
 */
interface FreeTextPatternReaderInterface
{
    /** Key of the notes with at least one personal-data indicator. */
    public const string ANY_PERSONAL_DATA = 'any_personal_data';

    /**
     * @param list<FreeTextPattern> $patterns
     *
     * @return array<string, array<string, int>> group key => pattern key => matching notes, sorted by group key
     */
    public function fetch(FreeTextEvaluationScope $scope, array $patterns): array;
}
