<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Shared\Application\PersonalData\PersonalDataReferenceProviderInterface;

/**
 * The test plugin's reference to an account, so that the core tests use the personal data hook (#2464).
 *
 * @psalm-suppress UnusedClass Tagged via PersonalDataReferenceProviderInterface.
 */
final readonly class TestVisitPersonalDataReferences implements PersonalDataReferenceProviderInterface
{
    #[\Override]
    public function personalDataReferences(): array
    {
        return ['test_visit.decided_by_id' => 'encounter_decisions'];
    }
}
