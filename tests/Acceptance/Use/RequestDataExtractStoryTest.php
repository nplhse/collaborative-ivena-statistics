<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Use;

use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Tests\Acceptance\AcceptanceTestCase;
use App\Tests\Research\Integration\Export\ExportFixtureTrait;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As a researcher with a participant account, I ask for a data extract. The Board approves my request, an
 * administrator adds the query and releases it, and I download the export after accepting the conditions.
 *
 * Five hospitals have six allocations in all (ExportFixtureTrait), so the query of all allocations reaches the
 * minimum of three hospitals and its file holds the count 6.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class RequestDataExtractStoryTest extends AcceptanceTestCase
{
    use ExportFixtureTrait;

    private const array REQUEST = [
        'title' => 'Allocations of the participating hospitals',
        'summary' => 'How many allocations the participating hospitals receive.',
        'institution' => 'University of Example',
        'purpose' => 'Compare allocation volumes over time.',
        'periodFrom' => '2024-01-01',
        'periodTo' => '2026-12-31',
        'population' => 'All allocations',
        'variables' => 'Number of allocations',
        'granularity' => 'Total',
        'recipients' => 'Research team',
        'description' => 'Background and method.',
        'dataNeeds' => 'The total number of allocations.',
        'responsiblePersons' => 'Prof. Responsible',
        'conflictsOfInterest' => 'none',
        'ethics' => 'Not needed',
    ];

    public function testAResearcherRequestsAnExtractAndDownloadsItAfterTheRelease(): void
    {
        $this->seedHospitals();
        UserFactory::new()->asParticipant()->create(['username' => 'alice', 'isVerified' => true]);
        UserFactory::new()->asBoardMember()->create(['username' => 'board', 'isVerified' => true]);
        UserFactory::new()->asAdmin()->create(['username' => 'admin', 'isVerified' => true]);

        $browser = $this->loginWithConsent($this->browser(), 'alice')->visit('/requests/data/new');
        foreach (self::REQUEST as $field => $value) {
            $browser->fillField('data_request['.$field.']', $value);
        }
        $browser
            ->click('Save draft')
            ->click('#data-request-submit-modal button[type="submit"]')
            ->assertSeeIn('[data-testid="data-request-status"]', 'Submitted')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;
        $request = self::getContainer()->get(DataRequestRepository::class)->findAll()[0];
        $page = '/requests/data/'.$request->getPublicIdString();

        $this->loginWithConsent($browser, 'board')
            ->visit($page)
            ->click('[data-testid="data-request-open-round"]')
            ->selectFieldOption('choice', 'approve')
            ->click('[data-testid="data-request-vote"]')
            ->assertSeeIn('[data-testid="data-request-status"]', 'Approved')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'admin')
            ->visit($page)
            ->fillField('query-new-name', 'total')
            ->fillField('query-new-description', 'All allocations.')
            ->fillField('query-new-sql', 'SELECT count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a')
            ->click('[data-testid="data-request-query-add"]')
            ->click('[data-testid="data-request-release-submit"]')
            ->assertElementAttributeContains('[data-testid="data-request-release-status"]', 'data-status', 'active')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'alice')
            ->visit($page)
            ->checkField('accept_conditions')
            ->click('[data-testid="data-request-export-start"]')
            ->assertElementAttributeContains('[data-testid="data-request-export-status"]', 'data-status', 'available')
            ->click('[data-testid="data-request-export-download"]')
            ->assertSuccessful()
            ->assertHeaderContains('Content-Type', 'application/gzip')
        ;
        self::assertSame(['allocations' => '6'], $this->firstRowOf($browser->client()->getInternalResponse()->getContent(), 'data-request-'.$request->getId().'-release-1/total.csv'));
    }

    /**
     * @return array<string, string>
     */
    private function firstRowOf(string $archive, string $file): array
    {
        // The page content of the browser is trimmed; the archive is read from the raw response.
        $path = sys_get_temp_dir().'/acceptance-export-'.bin2hex(random_bytes(6)).'.tar.gz';
        file_put_contents($path, $archive);
        try {
            $csv = (string) file_get_contents('phar://'.$path.'/'.$file);
        } finally {
            @unlink($path);
        }
        [$header, $row] = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), \array_slice(preg_split('/\R/', trim($csv)) ?: [], 0, 2));

        return array_combine(array_map(strval(...), $header), array_map(strval(...), $row));
    }
}
