<?php

declare(strict_types=1);

namespace App\User\Application\Contract;

use App\User\Domain\Enum\TwoFactorUnavailableReason;

/**
 * Whether two-factor authentication works on this installation, for the system diagnostics page (#2728). Reads only
 * configuration: no key, no fingerprint and no data about single accounts.
 */
interface TwoFactorStatusInterface
{
    /** Null while users can set up two-factor authentication. */
    public function unavailableReason(): ?TwoFactorUnavailableReason;

    /** Whether `app.security.two_factor.required_for_admins` is on, even while it has no effect. */
    public function isRequiredForAdminsConfigured(): bool;
}
