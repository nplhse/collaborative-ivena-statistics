<?php

declare(strict_types=1);

namespace App\Import\Application\DTO;

/** How long an import that is not finished will probably take, and how long the user has waited since the submission. */
final readonly class ImportDurationForecast
{
    private const int COMPARED_RUNS = 5;

    /** The late message never appears before this time. */
    private const int MINIMUM_PATIENCE_SECONDS = 60;

    private const int PATIENCE_WITHOUT_ESTIMATE_SECONDS = 300;

    private const int LATE_FACTOR = 2;

    private function __construct(
        /** Null without enough runs to compare. */
        public ?int $expectedSeconds,
        private int $elapsedSeconds,
    ) {
    }

    /**
     * The expected duration is the median of the runs with the most similar file size.
     *
     * @param list<array{fileSize: int, seconds: int}> $recentRuns finished runs of the same import type
     */
    public static function fromRecentRuns(array $recentRuns, int $fileSize, int $elapsedSeconds): self
    {
        if (\count($recentRuns) < self::COMPARED_RUNS) {
            return new self(null, $elapsedSeconds);
        }

        usort($recentRuns, static fn (array $a, array $b): int => abs($a['fileSize'] - $fileSize) <=> abs($b['fileSize'] - $fileSize));
        $seconds = array_column(\array_slice($recentRuns, 0, self::COMPARED_RUNS), 'seconds');
        sort($seconds);

        return new self($seconds[intdiv(self::COMPARED_RUNS, 2)], $elapsedSeconds);
    }

    public function isLate(): bool
    {
        $patience = null === $this->expectedSeconds
            ? self::PATIENCE_WITHOUT_ESTIMATE_SECONDS
            : max(self::MINIMUM_PATIENCE_SECONDS, self::LATE_FACTOR * $this->expectedSeconds);

        return $this->elapsedSeconds >= $patience;
    }
}
