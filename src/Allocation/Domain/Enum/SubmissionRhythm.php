<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * How often a hospital has agreed to submit its allocation data (#2101, ADR 050). A hospital without a chosen
 * rhythm (null) keeps the monthly reminder and the upload cycle derived from its history.
 */
enum SubmissionRhythm: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';
}
