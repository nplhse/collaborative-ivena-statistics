<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText;

/**
 * Small-cell rule of the free-text evaluation (#1571): a count from 1 to `minCell - 1` is not shown, so that a
 * breakdown by hospital or month cannot point to single cases. 0 stays 0. `minCell = 1` shows every count.
 */
final readonly class SmallCellPolicy
{
    public const int DEFAULT_MIN_CELL = 10;

    public function __construct(
        public int $minCell = self::DEFAULT_MIN_CELL,
    ) {
        if ($minCell < 1) {
            throw new \InvalidArgumentException('The small-cell threshold must be at least 1.');
        }
    }

    public function isSuppressed(int $count): bool
    {
        return $count > 0 && $count < $this->minCell;
    }

    /**
     * The count, or `null` when it is suppressed.
     */
    public function value(int $count): ?int
    {
        return $this->isSuppressed($count) ? null : $count;
    }

    /**
     * Text of a suppressed cell, `< 10` for the default threshold.
     */
    public function label(): string
    {
        return \sprintf('< %d', $this->minCell);
    }
}
