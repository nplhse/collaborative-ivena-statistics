<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

/**
 * Written form of a call sign (ADR 054).
 */
enum CallSignForm: string
{
    /** Three number groups, such as `3-83-1`. */
    case FULL = 'full';

    /** Two number groups after a regional code, such as `WM 3-83`. */
    case SHORT = 'short';

    /** Digits without separator after a regional code, such as `MB 382`. */
    case COMPACT = 'compact';
}
