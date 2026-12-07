<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * How often a hospital has agreed to submit its allocation data (#2101, ADR 051). A hospital without a chosen
 * rhythm (null) keeps the monthly reminder and the upload cycle derived from its history.
 */
enum SubmissionRhythm: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    /** Longest observed cycle suggested as monthly: the monthly "delayed" deadline (ADR 051). */
    public const int SUGGEST_MONTHLY_UP_TO_DAYS = 45;

    /** Longest observed cycle suggested as quarterly: the quarterly "late" deadline (ADR 051). */
    public const int SUGGEST_QUARTERLY_UP_TO_DAYS = 182;

    /**
     * The rhythm that fits a usual upload cycle derived from the hospital's history. Only a suggestion for the owner;
     * it is never stored without their choice.
     */
    public static function suggestedForCycle(int $observedCycleDays): self
    {
        return match (true) {
            $observedCycleDays <= self::SUGGEST_MONTHLY_UP_TO_DAYS => self::Monthly,
            $observedCycleDays <= self::SUGGEST_QUARTERLY_UP_TO_DAYS => self::Quarterly,
            default => self::Yearly,
        };
    }
}
