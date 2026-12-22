<?php

declare(strict_types=1);

namespace App\Statistics\Application\TimeSeries;

/**
 * How much data lies behind one point of a time series (#2997, design guidelines "Time series").
 */
enum TimeSeriesDataLevel: string
{
    /** Data was delivered for the whole period of the point; the value is shown, also when it is zero. */
    case Complete = 'complete';

    /** Data was delivered for a part of the period; the value is shown and marked as incomplete. */
    case Partial = 'partial';

    /** No data was delivered; the point has no value and the line has a gap. */
    case Missing = 'missing';
}
