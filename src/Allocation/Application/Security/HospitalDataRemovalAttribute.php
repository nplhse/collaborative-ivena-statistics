<?php

declare(strict_types=1);

namespace App\Allocation\Application\Security;

/**
 * Security attributes of the removal of a hospital's data (#1539), checked by HospitalDataRemovalVoter.
 */
final class HospitalDataRemovalAttribute
{
    /** Starting the removal; subject the Hospital. Responsible person or ROLE_ADMIN. */
    public const string REMOVE = 'HOSPITAL_DATA_REMOVE';

    /**
     * Following a removal; subject the HospitalDataRemovalRun. The person who started it or ROLE_ADMIN: the
     * responsible person loses the hospital when the removal starts, so the hospital permissions do not decide this.
     */
    public const string VIEW_RUN = 'HOSPITAL_DATA_REMOVAL_VIEW_RUN';
}
