<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\DataCatalog;

/**
 * A winter and a summer time of day in a time zone and the same instant in UTC, for the note on reconstructing
 * absolute times from local values (#1499).
 */
final class DataCatalogTimeZoneExamples
{
    private const array LOCAL_TIMES = ['2026-01-15 14:30', '2026-07-01 14:30'];

    /**
     * @return list<array{local: string, utc: string}>
     */
    public static function for(\DateTimeZone $timeZone): array
    {
        $utc = new \DateTimeZone('UTC');

        return array_map(
            static fn (string $local): array => [
                'local' => $local,
                'utc' => new \DateTimeImmutable($local, $timeZone)->setTimezone($utc)->format('Y-m-d H:i'),
            ],
            self::LOCAL_TIMES,
        );
    }
}
