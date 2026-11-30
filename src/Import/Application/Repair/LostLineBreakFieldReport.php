<?php

declare(strict_types=1);

namespace App\Import\Application\Repair;

/**
 * Result for one text field of one import (#1006). Counts of distinct source values unless named "rows".
 */
final readonly class LostLineBreakFieldReport
{
    public function __construct(
        public LostLineBreakField $field,
        /** Distinct values in the source file that contain a line break. */
        public int $valuesWithBreaks,
        /** Stored rows that already keep the line breaks. */
        public int $intactRows,
        /** Stored rows whose value lost its line breaks and can be restored. */
        public int $affectedRows,
        /** Rows written (0 in a dry run). */
        public int $repairedRows,
        /** Values whose flattened form belongs to several source values; left unchanged. */
        public int $ambiguousValues,
        /** Values that would exceed the column length with their line breaks; left unchanged. */
        public int $tooLongValues,
    ) {
    }
}
