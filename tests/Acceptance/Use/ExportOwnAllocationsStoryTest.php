<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Use;

use App\Tests\Acceptance\AcceptanceTestCase;
use App\Tests\Acceptance\Data\ArrangesHospitalWithCatalog;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As the owner of a hospital, I export the allocations of my hospital for a period with the export tool. The tool
 * tells me how many rows the file will have, and I download them as CSV.
 *
 * The upload of the allocation fixture brings 4 allocations from January to March 2025, so the export of the first
 * quarter has 4 rows.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class ExportOwnAllocationsStoryTest extends AcceptanceTestCase
{
    use ArrangesHospitalWithCatalog;

    public function testAnOwnerExportsTheAllocationsOfAQuarterAsCsv(): void
    {
        $hospital = $this->hospitalOwnedBy('alice');
        $browser = $this->loginWithConsent($this->browser(), 'alice');
        $this->upload($browser, $hospital, 'First quarter', 'Allocation', 'allocations.csv');

        $browser
            ->visit('/tools')
            ->click('[href="/tools/allocation-export"]')
            ->assertOn('/tools/allocation-export')
        ;
        $form = $browser->crawler()->filter('#export-allocations-form')->form();
        $form['own_hospital_allocations_export[dateFrom]'] = '2025-01-01';
        $form['own_hospital_allocations_export[dateTo]'] = '2025-03-31';
        $values = $form->getPhpValues();

        // In the browser, Turbo sends the form to the estimate and shows the answer in its frame; the download button
        // of that answer sends the same form again. The test sends both requests the same way.
        $client = $browser->client();
        $estimate = $client->request(Request::METHOD_POST, '/tools/allocation-export/estimate', $values, [], ['HTTP_TURBO_FRAME' => 'export-estimate']);
        self::assertSame('4 records will be exported.', trim($estimate->filter('[data-testid="export-estimate-ok"]')->text()));

        $client->request(Request::METHOD_POST, '/tools/allocation-export/download', [...$values, '_token' => (string) $estimate->filter('input[name="_token"]')->attr('value')]);
        $response = $client->getInternalResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/csv', (string) $response->getHeader('Content-Type'));
        $rows = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), preg_split('/\R/', trim($response->getContent())) ?: []);
        self::assertCount(1 + 4, $rows, 'the header and the 4 allocations');
        $first = array_combine(array_map(static fn (?string $name): string => trim((string) $name, "\u{FEFF}"), $rows[0]), $rows[1]);
        self::assertSame(['2025-01-07 13:14:00', 'KH Test'], [$first['Arrival at'], $first['Hospital']]);
    }
}
