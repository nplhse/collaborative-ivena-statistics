<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Data;

use App\Tests\Acceptance\AcceptanceTestCase;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As the owner of a hospital, I upload an IVENA allocation export. The import tells me that one row was rejected,
 * and the other allocations show up in Explore and in the statistics of my hospital.
 *
 * The file has five rows; the row with age 100 is outside the allowed ages, so 4 are imported and 1 (20 %) is rejected.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class UploadAllocationsStoryTest extends AcceptanceTestCase
{
    use ArrangesHospitalWithCatalog;

    public function testAnOwnerUploadsAllocationsAndSeesThemWithTheRejectedRow(): void
    {
        $hospital = $this->hospitalOwnedBy('alice');

        $browser = $this->loginWithConsent($this->browser(), 'alice');
        $import = $this->upload($browser, $hospital, 'January export', 'Allocation', 'allocations.csv');

        $browser
            ->visit('/import/'.$import->getId())
            ->assertSeeIn('[data-testid="import-status-badge"]', 'Partial')
            ->assertSeeIn('#import-imported-records', '4 Allocations imported')
            ->assertSee('Rejected rows 1')
            ->assertSee('Rejection Rate 20.00%')
            ->visit('/explore/allocation')
            ->assertSee('4 results across 1 page.')
            ->visit(sprintf('/statistics/?scope=hospital:%d&period=all', $hospital->getId()))
            ->assertSeeIn('[data-testid="stats-hospital-summary"]', 'Total allocations 4')
        ;
    }
}
