<?php

declare(strict_types=1);

namespace App\User\Application\AccountRemoval;

/**
 * Who started the removal of an account (ADR 052, section 5).
 */
enum AccountRemovalTrigger: string
{
    /** The person in the account settings (#1575). */
    case Self = 'self';

    /** An administrator in the backend. */
    case Admin = 'admin';
}
