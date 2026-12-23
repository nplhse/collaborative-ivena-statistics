<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Data;

use App\Tests\Acceptance\AcceptanceTestCase;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As the owner of a hospital, I delete an import I uploaded by mistake. Its allocations disappear from Explore and
 * from the statistics of my hospital.
 *
 * The file is the one of the upload story: 4 allocations are imported, and after the deletion none are left.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class DeleteImportStoryTest extends AcceptanceTestCase
{
    use ArrangesHospitalWithCatalog;

    public function testAnOwnerDeletesAnImportAndItsDataDisappears(): void
    {
        $hospital = $this->hospitalOwnedBy('alice');
        $statistics = sprintf('/statistics/?scope=hospital:%d&period=all', $hospital->getId());

        $browser = $this->loginWithConsent($this->browser(), 'alice');
        $import = $this->upload($browser, $hospital, 'Wrong export', 'Allocation', 'allocations.csv');
        $browser
            ->visit('/explore/allocation')
            ->assertSee('4 results across 1 page.')
            ->visit($statistics)
            ->assertSeeIn('[data-testid="stats-hospital-summary"]', 'Total allocations 4')
        ;

        $browser
            ->visit('/import/'.$import->getId())
            ->click('Delete permanently')
            ->assertOn('/import')
            ->assertNotSee('Wrong export')
            ->visit('/explore/allocation')
            ->assertNotSee('4 results across 1 page.')
            ->assertElementCount('[data-testid="data-table-row-link"]', 0)
            ->visit($statistics)
            ->assertSeeIn('[data-testid="stats-overview-empty"]', 'No allocations imported yet')
        ;
    }
}
