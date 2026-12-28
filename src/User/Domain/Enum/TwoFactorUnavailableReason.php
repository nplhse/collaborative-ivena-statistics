<?php

declare(strict_types=1);

namespace App\User\Domain\Enum;

/**
 * Why users cannot set up two-factor authentication on this installation (#2728, ADR 040).
 */
enum TwoFactorUnavailableReason: string
{
    /** Demo environment: its accounts are shared, so two-factor authentication is off on purpose (ADR 023). */
    case DemoMode = 'demo_mode';
    /** `APP_TWO_FACTOR_KEY` is empty or not 64 hex characters. */
    case MissingKey = 'missing_key';
    /** PHP lacks the `sodium` extension (#2652). */
    case MissingSodium = 'missing_sodium';
}
