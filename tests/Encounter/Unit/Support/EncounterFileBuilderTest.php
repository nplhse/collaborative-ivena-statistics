<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Support;

use App\Tests\Support\Encounter\EncounterFileBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The test file builder writes the exchange format: manifest line, header and rows. The ED visit builder on top:
 * plugins/ed-visit/tests/Unit/Support/EdVisitFileBuilderTest.
 */
final class EncounterFileBuilderTest extends TestCase
{
    public function testBuildsManifestHeaderAndRowsOfAnySchema(): void
    {
        $file = EncounterFileBuilder::for('probe', ['record_fingerprint', 'case_key', 'note'], 'probe:v1')
            ->row(['record_fingerprint' => 'f1', 'case_key' => EncounterFileBuilder::caseKey('A'), 'note' => 'x'])
            ->row(['record_fingerprint' => 'f2'])
            ->build();

        self::assertSame(
            '#encounter-exchange;schema=probe;schema_version=1;profile=synthetic;profile_version=1;tool=1.0.0;key_check='.EncounterFileBuilder::KEY_CHECK.";fingerprint=probe:v1;rows=2\n"
            ."record_fingerprint;case_key;note\n"
            .'f1;'.hash('sha256', 'case|A').";x\n"
            ."f2;;\n",
            $file,
        );
    }

    public function testManifestOverridesAndDeclaredRows(): void
    {
        $file = EncounterFileBuilder::for('probe', ['a'], 'probe:v1', schemaVersion: 2, profile: 'other')
            ->manifest('tool', null)
            ->manifest('key_check', 'bb')
            ->declaredRows(5)
            ->build();

        self::assertSame("#encounter-exchange;schema=probe;schema_version=2;profile=other;profile_version=1;key_check=bb;fingerprint=probe:v1;rows=5\na\n", $file);
    }
}
