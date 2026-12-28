<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital\ShortName;

interface ShortNameSightingRecorderInterface
{
    /**
     * Stores where one import found short names. A name that is not in the list yet is added unassigned (ADR 055): a
     * file uploaded for the wrong hospital must not give that hospital the other's name.
     *
     * @param array<int|string, int> $nameRows      short name => rows in the import; PHP turns a numeric name into an int
     * @param bool                   $addToExisting whether the import counts for a name already found in files of this
     *                                              hospital; false when the import was counted before
     */
    public function record(int $hospitalId, array $nameRows, bool $addToExisting): void;
}
