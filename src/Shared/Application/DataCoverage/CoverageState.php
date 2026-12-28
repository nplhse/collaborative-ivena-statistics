<?php

declare(strict_types=1);

namespace App\Shared\Application\DataCoverage;

/**
 * For which part of a period data exists: the states of a month or a day in every display of the data coverage
 * (#3247). The value is also the CSS class of the cell (`.coverage-cell.is-…`).
 * See docs/03-development/design-guidelines.md#data-coverage-of-a-period.
 */
enum CoverageState: string
{
    /** Data exists for the whole month or the day. */
    case Covered = 'covered';
    /** Data exists only for some days of the month. */
    case Partial = 'partial';
    /** Data was delivered, and it contains no records for this month or day. */
    case NoRecords = 'no-records';
    /** No data between periods with data. Something may be missing. */
    case Gap = 'gap';
    /** No data after the last delivery. Nothing is missing yet. */
    case NotDelivered = 'not-delivered';
    /** The current month. It is never complete. */
    case InProgress = 'in-progress';
}
