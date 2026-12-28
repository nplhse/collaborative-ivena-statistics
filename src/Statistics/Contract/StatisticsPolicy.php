<?php

declare(strict_types=1);

namespace App\Statistics\Contract;

/**
 * Which hospitals a plugin contribution to statistics may include (ADR 059, "Visibility and permissions"). The core
 * checks it; a contribution only declares it.
 */
enum StatisticsPolicy: string
{
    /** One or more hospitals for which the viewer holds every required permission. */
    case OwnHospitals = 'own_hospitals';

    /** Results that include further participating hospitals that released their data. */
    case Shared = 'shared';
}
