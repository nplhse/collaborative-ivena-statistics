<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital\ShortName;

/**
 * Why a short name was or was not assigned to a hospital automatically (#2646, ADR 055).
 */
enum ShortNameMatchOutcome: string
{
    /** Most similar to one catalog hospital by a clear margin and found in that hospital's own files. */
    case Assigned = 'assigned';

    /** No catalog name is similar enough. */
    case NotSimilar = 'not_similar';

    /** Two or more catalog names are about equally similar. */
    case Ambiguous = 'ambiguous';

    /** Clearly the name of a hospital, but found only in files of other hospitals. */
    case NotInOwnFiles = 'not_in_own_files';
}
