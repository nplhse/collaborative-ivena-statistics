<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

/**
 * The UI hooks of the test bundle (#2891) show their entries only to this role. No account has it, so the entries do
 * not change the pages other tests check; `TestBundleUiHooksTest` signs in with it.
 */
final class InpatientStayUiAccess
{
    public const string ROLE = 'ROLE_INPATIENT_STAY_TEST';
}
