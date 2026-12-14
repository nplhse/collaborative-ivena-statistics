<?php

declare(strict_types=1);

namespace App\Shared\Application\Redaction;

/**
 * Why an administrator redacted a contribution (ADR 052, section 6). Stored in the `comment.redacted` audit entry
 * instead of a free-text reason, which could hold personal details again.
 */
enum RedactionReason: string
{
    case PersonalData = 'personal_data';
    case ContactDetails = 'contact_details';
    case ThirdParty = 'third_party';
    case Other = 'other';

    /** Translation key in the `shared` domain. */
    public function labelKey(): string
    {
        return 'redaction.reason.'.$this->value;
    }
}
