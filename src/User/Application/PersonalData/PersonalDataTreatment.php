<?php

declare(strict_types=1);

namespace App\User\Application\PersonalData;

/**
 * What the account removal does with a category of personal data (ADR 052), as the overview tells the person.
 */
enum PersonalDataTreatment: string
{
    /** Replaced or cleared in place; the account number stays. */
    case Replaced = 'replaced';
    /** Deleted. */
    case Removed = 'removed';
    /** Kept; the reference shows "Deleted user". */
    case Kept = 'kept';
}
