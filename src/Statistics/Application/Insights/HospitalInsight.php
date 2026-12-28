<?php

declare(strict_types=1);

namespace App\Statistics\Application\Insights;

final readonly class HospitalInsight
{
    public function __construct(
        public string $title,
        public string $body,
        public HospitalInsightTrend $trend,
        public ?string $linkUrl = null,
        /** Short remark shown with the insight, for example that it ignores the report's filters. */
        public ?string $note = null,
        /** Whether the change is good news. Null: it has no rating, and its arrow stays grey (#3298). */
        public ?bool $favourable = null,
    ) {
    }
}
