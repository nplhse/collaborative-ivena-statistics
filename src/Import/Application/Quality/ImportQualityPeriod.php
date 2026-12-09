<?php

declare(strict_types=1);

namespace App\Import\Application\Quality;

/**
 * Period switch of the import quality page (#2113): the last 30, 90 or 365 Berlin calendar days.
 */
enum ImportQualityPeriod: int
{
    case Month = 30;
    case Quarter = 90;
    case Year = 365;

    public static function fromQuery(?string $value): self
    {
        return self::tryFrom((int) $value) ?? self::Month;
    }
}
