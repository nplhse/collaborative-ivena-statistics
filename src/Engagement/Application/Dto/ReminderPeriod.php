<?php

declare(strict_types=1);

namespace App\Engagement\Application\Dto;

use App\Allocation\Domain\Enum\SubmissionRhythm;

/**
 * The periods of one submission reminder (#2101, ADR 051): the upload period it asks for (the period that ended last)
 * and the reporting period before it, whose figures the reminder shows. Ends are exclusive.
 */
final readonly class ReminderPeriod
{
    public function __construct(
        public SubmissionRhythm $rhythm,
        public \DateTimeImmutable $uploadStart,
        public \DateTimeImmutable $uploadEnd,
        public \DateTimeImmutable $reportingStart,
        public \DateTimeImmutable $reportingEnd,
        /** Dispatch period of the upload period: `2026-11`, `2026-Q3` or `2026`. */
        public string $uploadKey,
        /** Same format for the reporting period. */
        public string $reportingKey,
    ) {
    }

    /**
     * Unit of the period for texts: `month`, `quarter` or `year`.
     */
    public function unit(): string
    {
        return match ($this->rhythm) {
            SubmissionRhythm::Monthly => 'month',
            SubmissionRhythm::Quarterly => 'quarter',
            SubmissionRhythm::Yearly => 'year',
        };
    }
}
