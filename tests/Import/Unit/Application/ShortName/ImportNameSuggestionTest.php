<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\ShortName;

use App\Import\Application\ShortName\ImportNameSuggestion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportNameSuggestionTest extends TestCase
{
    private const array REPLACEMENTS = [
        'Klinikum Nord' => 'Kreiskrankenhaus Süd',
        'Nordstadt' => 'Südheim',
        'KN' => 'Kreiskrankenhaus Süd',
        'Klinikum Nord Notaufnahme' => 'Kreiskrankenhaus Süd',
    ];

    #[DataProvider('names')]
    public function testReplacesTheSourceHospitalLongestFirst(string $source, string $expected): void
    {
        self::assertSame($expected, ImportNameSuggestion::suggest($source, self::REPLACEMENTS));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'hospital name' => ['Klinikum Nord 2026-11', 'Kreiskrankenhaus Süd 2026-11'];
        yield 'ignores case' => ['klinikum nord November', 'Kreiskrankenhaus Süd November'];
        yield 'city' => ['IVENA Nordstadt Q4', 'IVENA Südheim Q4'];
        yield 'longest match first' => ['Klinikum Nord Notaufnahme 11', 'Kreiskrankenhaus Süd 11'];
        yield 'alias' => ['Export KN 11/2026', 'Export Kreiskrankenhaus Süd 11/2026'];
        yield 'nothing to replace' => ['Export November', 'Export November'];
    }

    public function testEmptyReplacementsAreIgnored(): void
    {
        self::assertSame('Klinikum Nord', ImportNameSuggestion::suggest('Klinikum Nord', ['' => 'X', 'Nord' => '']));
    }
}
