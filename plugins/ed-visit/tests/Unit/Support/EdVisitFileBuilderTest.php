<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Support;

use App\Tests\Support\Encounter\EncounterFileBuilder;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitFileBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The ED visit test file builder writes the `ed_visit` v1 exchange format on top of the core EncounterFileBuilder.
 * Moved from the core EncounterFileBuilderTest (#2714).
 */
final class EdVisitFileBuilderTest extends TestCase
{
    public function testEdVisitFilesKeepTheirFormat(): void
    {
        $file = EdVisitFileBuilder::create()
            ->visit('A', '2026-10-01T08:15', 'case-1')
            ->build();

        $lines = explode("\n", $file);
        $header = EdVisitFileBuilder::headerV1();
        $cells = array_combine($header, explode(';', $lines[2]));

        self::assertSame('#encounter-exchange;schema=ed_visit;schema_version=1;profile=orbis-mts;profile_version=1;tool=1.0.0;key_check='.EdVisitFileBuilder::KEY_CHECK.';fingerprint=ed-visit:v1;rows=1', $lines[0]);
        self::assertSame(implode(';', $header), $lines[1]);
        self::assertSame(EdVisitFileBuilder::fingerprint('A'), $cells['visit_fingerprint']);
        self::assertSame(EncounterFileBuilder::caseKey('case-1'), $cells['case_key']);
        self::assertSame('2026-10-01T08:15', $cells['first_assessment_contact_at']);
        self::assertSame('', $lines[3]);
        self::assertCount(4, $lines);
    }
}
