<?php

declare(strict_types=1);

namespace App\Admin\Application\Service;

/**
 * Rejected rows per row read of one import, in percent, with the colour of the admin import list (#2661):
 * up to 1 % success, up to 5 % warning, above that danger.
 */
final readonly class ImportRejectionRate
{
    private const float SUCCESS_UP_TO = 1.0;
    private const float WARNING_UP_TO = 5.0;

    private function __construct(
        public float $percent,
        public string $tone,
    ) {
    }

    /** Null when the import read no rows or has not counted them yet. */
    public static function of(?int $rowsRead, ?int $rowsRejected): ?self
    {
        if (null === $rowsRead || $rowsRead <= 0) {
            return null;
        }

        $percent = (float) ($rowsRejected ?? 0) / (float) $rowsRead * 100.0;

        return new self($percent, match (true) {
            $percent <= self::SUCCESS_UP_TO => 'success',
            $percent <= self::WARNING_UP_TO => 'warning',
            default => 'danger',
        });
    }
}
