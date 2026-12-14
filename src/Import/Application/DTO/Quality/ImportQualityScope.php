<?php

declare(strict_types=1);

namespace App\Import\Application\DTO\Quality;

use App\Import\Application\Quality\ImportQualityPeriod;

/**
 * Which imports the import quality page reads (#2113).
 *
 * An import belongs to the period when its export period overlaps the selected days, and to the comparison
 * window when its export period overlaps the 90 days before them. The bounds are Berlin calendar days, compared
 * with the export period as stored (wall-clock time of the export). Only allocation imports with status Partial
 * or Completed count.
 */
final readonly class ImportQualityScope
{
    public const int COMPARISON_DAYS = 90;

    private const string TIMEZONE = 'Europe/Berlin';

    /**
     * @param \DateTimeImmutable $from           first day of the period, 00:00
     * @param \DateTimeImmutable $untilExclusive day after the last day of the period, 00:00
     */
    public function __construct(
        public ImportQualityPeriod $period,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $untilExclusive,
        public ?int $hospitalId = null,
    ) {
    }

    public static function forPeriod(ImportQualityPeriod $period, \DateTimeImmutable $now, ?int $hospitalId = null): self
    {
        $today = new \DateTimeImmutable($now->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('Y-m-d'));

        return new self(
            $period,
            $today->modify(\sprintf('-%d days', $period->value - 1)),
            $today->modify('+1 day'),
            null !== $hospitalId && $hospitalId > 0 ? $hospitalId : null,
        );
    }

    /** First day of the comparison window used to tell whether a reason is new. */
    public function comparisonFrom(): \DateTimeImmutable
    {
        return $this->from->modify(\sprintf('-%d days', self::COMPARISON_DAYS));
    }

    /** Last day of the period, for display and for the import list filter (inclusive). */
    public function until(): \DateTimeImmutable
    {
        return $this->untilExclusive->modify('-1 day');
    }
}
