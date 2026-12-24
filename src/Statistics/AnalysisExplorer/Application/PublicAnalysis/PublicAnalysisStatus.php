<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\PublicAnalysis;

enum PublicAnalysisStatus: string
{
    case Shown = 'shown';
    /** The comparison rule or the remainder check withholds the result from guests. */
    case Withheld = 'withheld';
    case NoData = 'no_data';
    /** The view is deleted, private or not allowed on public pages. */
    case NotAllowed = 'not_allowed';
    /** The computation failed; the next request tries again. */
    case Failed = 'failed';
}
