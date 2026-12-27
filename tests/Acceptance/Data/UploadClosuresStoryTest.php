<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Data;

use App\Tests\Acceptance\AcceptanceTestCase;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As the owner of a hospital, I upload an IVENA closure list. The closures show up in the closure analytics of my
 * hospital.
 *
 * The file has two closures of Kardiologie, 60 and 30 minutes, so the hospital was closed for 1 h 30 min in all.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class UploadClosuresStoryTest extends AcceptanceTestCase
{
    use ArrangesHospitalWithCatalog;

    public function testAnOwnerUploadsClosuresAndSeesThemInTheClosureAnalytics(): void
    {
        $hospital = $this->hospitalOwnedBy('alice');

        $browser = $this->loginWithConsent($this->browser(), 'alice');
        $import = $this->upload($browser, $hospital, 'January closures', 'Closure', 'closures.csv');

        $browser
            ->visit('/import/'.$import->getId())
            ->assertSeeIn('[data-testid="import-status-badge"]', 'Completed')
            ->assertSee('2 Closures imported')
            // The closures are from January 2025, so the analytics are opened for all time.
            ->visit(sprintf('/statistics/closure-analytics?scope=hospital:%d&period=all', $hospital->getId()))
        ;
        // The page loads its blocks in lazy frames (#1012); a browser requests them right after the page.
        $durationFrame = $browser->crawler()->filter('turbo-frame#stats-closure-duration')->attr('src');
        $analysisFrame = $browser->crawler()->filter('turbo-frame#stats-closure-analysis')->attr('src');
        self::assertNotNull($durationFrame);
        self::assertNotNull($analysisFrame);

        $browser
            ->visit($durationFrame)
            ->assertSeeIn('turbo-frame#stats-closure-duration', "Actual closure time 1\u{a0}h 30\u{a0}min")
            ->visit($analysisFrame)
            ->assertSee('Individual closure 100.0% 2 events · 1 h 30 min')
        ;
    }
}
