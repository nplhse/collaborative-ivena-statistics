<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Mapping;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AllocationRowNormalizationTraitTest extends TestCase
{
    /**
     * @param array<string, string|null> $row
     */
    #[DataProvider('stringOrNullProvider')]
    public function testGetStringOrNullReturnsTheTrimmedCellOrNull(array $row, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::getStringOrNull($row, 'enr');

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{array<string, string|null>, string|null}>
     */
    public static function stringOrNullProvider(): iterable
    {
        yield 'missing key' => [[], null];
        yield 'null cell' => [['enr' => null], null];
        yield 'empty cell' => [['enr' => ''], null];
        yield 'whitespace only' => [['enr' => '   '], null];
        yield 'value is trimmed' => [['enr' => ' 123456 '], '123456'];
    }

    #[DataProvider('dateTimeCombineProvider')]
    public function testCombineDateAndTime(?string $date, ?string $time, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::combineDateAndTime($date, $time);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null, string|null}>
     */
    public static function dateTimeCombineProvider(): iterable
    {
        yield 'ok HH:MM' => ['01.01.2025', '12:34', '01.01.2025 12:34'];
        yield 'four-digit year issue 124 example' => ['16.04.2022', '19:36', '16.04.2022 19:36'];
        yield 'two-digit year normalized to four-digit' => ['16.04.22', '19:36', '16.04.2022 19:36'];
        yield 'empty date string' => ['', '12:34', null];
        yield 'trim seconds' => ['01.01.2025', '12:34:56', '01.01.2025 12:34'];
        yield 'missing time' => ['01.01.2025', null, null];
        yield 'missing date' => [null, '12:34', null];
        yield 'both missing' => [null, null, null];
    }

    #[DataProvider('normalizeImportDatePartProvider')]
    public function testNormalizeImportDatePart(?string $date, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeImportDatePart($date);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function normalizeImportDatePartProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'empty string' => ['', null];
        yield 'whitespace only' => ['   ', null];
        yield 'non dotted format passthrough' => ['2022-04-16', '2022-04-16'];
        yield 'single digit year segment passthrough' => ['16.04.2', '16.04.2'];
        yield 'three digit year segment passthrough' => ['16.04.202', '16.04.202'];
        yield 'unparseable dotted date passthrough' => ['16.04.xx', '16.04.xx'];
    }

    #[DataProvider('ageProvider')]
    public function testNormalizeAge(?string $input, ?int $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeAge($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, int|null}>
     */
    public static function ageProvider(): iterable
    {
        yield 'null -> null' => [null, null];
        yield 'empty -> null' => ['', null];
        yield 'spaces -> int' => [' 23 ', 23];
        yield 'numeric -> int' => ['42', 42];
        yield 'zero -> 0' => ['0', 0];
        yield 'non-numeric' => ['abc', null];
    }

    #[DataProvider('booleanProvider')]
    public function testNormalizeBoolean(?string $input, ?bool $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeBoolean($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, bool|null}>
     */
    public static function booleanProvider(): iterable
    {
        yield 'suffix plus' => ['S+', true];
        yield 'suffix minus' => ['S-', false];
        yield 'work accident plus' => ['BG+', true];
        yield 'work accident minus' => ['BG-', false];
        yield 'German yes' => ['ja', true];
        yield 'German no' => ['nein', false];
        yield 'German yes, capitalised' => ['Ja', true];
        yield 'pregnancy flag' => ['Schwanger', true];
        yield 'falsch' => ['falsch', false];
        yield '1' => ['1', true];
        yield '0' => ['0', false];
        yield 'x' => ['x', true];
        yield 'unknown -> null' => ['maybe', null];
        yield 'empty -> null' => ['', null];
        yield 'null  -> null' => [null, null];
    }

    #[DataProvider('genderProvider')]
    public function testNormalizeGender(?string $input, string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeGender($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, 'M'|'F'|'X'}>
     */
    public static function genderProvider(): iterable
    {
        yield 'M' => ['M', 'M'];
        yield 'm' => ['m', 'M'];
        yield 'W' => ['W', 'F'];
        yield 'w' => ['w', 'F'];
        yield 'D->X' => ['D', 'X'];
        yield 'X' => ['X', 'X'];
        yield 'empty' => ['', 'X'];
        yield 'null' => [null, 'X'];
        yield 'other' => ['unknown', 'X'];
    }

    #[TestWith([null, null])]
    #[TestWith(['k.A.', null])]
    #[TestWith(['Keine', null])]
    #[TestWith(['I-', null])]
    #[TestWith(['I+', 'I+'])]
    #[TestWith(['MRSA', 'MRSA'])]
    public function testNormalizeInfection(?string $input, ?string $expected): void
    {
        self::assertSame($expected, ExposedAllocationRowNormalization::normalizeInfection($input));
    }

    #[DataProvider('transportProvider')]
    public function testNormalizeTransportType(?string $input, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeTransportType($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, 'G'|'A'|null}>
     */
    public static function transportProvider(): iterable
    {
        yield 'Boden upper' => ['BODEN', 'G'];
        yield 'Boden mixed' => ['Boden', 'G'];
        yield 'boden lower' => ['boden', 'G'];
        yield 'Luft upper' => ['LUFT', 'A'];
        yield 'Luft mixed' => ['Luft', 'A'];
        yield 'luft lower' => ['luft', 'A'];
        yield 'NAW -> Boden' => ['NAW', 'G'];
        yield 'KTW -> Boden' => ['KTW', 'G'];
        yield 'ITW -> Boden' => ['ITW', 'G'];
        yield 'MZF -> Boden' => ['MZF', 'G'];
        yield 'RTW -> Boden' => ['RTW', 'G'];
        yield 'unknown -> null' => ['HEL', null];
        yield 'empty -> null' => ['', null];
        yield 'null  -> null' => [null, null];
    }

    #[DataProvider('urgencyProvider')]
    public function testNormalizeUrgencyFromPZC(?string $input, ?int $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeUrgencyFromPZC($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, int|null}>
     */
    public static function urgencyProvider(): iterable
    {
        yield 'valid: last digit 1' => ['123451', 1];
        yield 'valid: last digit 2' => ['000002', 2];
        yield 'valid: last digit 3' => ['999993', 3];
        yield 'valid: last digit 0' => ['123450', null];
        yield 'invalid: too short' => ['12345', null];
        yield 'invalid: too long' => ['1234567', null];
        yield 'invalid: non-digit' => ['12a456', null];
        yield 'invalid: null' => [null, null];
        yield 'invalid: whitespace trimmed' => [' 123451 ', 1];
    }

    #[DataProvider('codeProvider')]
    public function testNormalizeCodeFromPZCReturnsTheFirstThreeDigits(?string $input, ?int $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeCodeFromPZC($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, int|null}>
     */
    public static function codeProvider(): iterable
    {
        yield 'six digits' => ['123451', 123];
        yield 'whitespace trimmed' => [' 332012 ', 332];
        yield 'leading zeros' => ['012341', 12];
        yield 'too short' => ['12345', null];
        yield 'non-digit' => ['12a456', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('indicationProvider')]
    public function testNormalizeIndication(?string $input, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeIndication($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function indicationProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'empty string' => ['', ''];
        yield 'whitespace only' => ['   ', ''];
        yield 'plain label unchanged' => [
            'Gefäßchirurgischer Notfall, sonstiger',
            'Gefäßchirurgischer Notfall, sonstiger',
        ];
        yield '3-digit prefix' => [
            '299 Gefäßchirurgischer Notfall, sonstiger',
            'Gefäßchirurgischer Notfall, sonstiger',
        ];
        yield '6-digit prefix' => [
            '299123 Gefäßchirurgischer Notfall, sonstiger',
            'Gefäßchirurgischer Notfall, sonstiger',
        ];
        yield 'fixture style' => ['123 Test Indication', 'Test Indication'];
        yield 'leading whitespace' => ['  123 Test Indication', 'Test Indication'];
        yield 'gestational age is not a prefix' => [
            '32+0 SSW bis 36+6 SSW und jede Wachstumsstörung',
            '32+0 SSW bis 36+6 SSW und jede Wachstumsstörung',
        ];
        yield 'stemi with quotes' => ['STEMI / "OMI"', 'STEMI / "OMI"'];
        yield 'stemi with 3-digit prefix' => ['332 STEMI / "OMI"', 'STEMI / "OMI"'];
    }

    #[DataProvider('dispatchAreaProvider')]
    public function testNormalizeDispatchArea(?string $input, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeDispatchArea($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function dispatchAreaProvider(): iterable
    {
        yield 'issue 126 Groá-Gerau typo' => ['Groá-Gerau', 'Groß-Gerau'];
        yield 'issue 122 trailing Kreis without dash' => ['Rheingau Taunus Kreis', 'Rheingau Taunus'];
        yield 'unchanged canonical name' => ['Rheingau Taunus', 'Rheingau Taunus'];
        yield 'leading Leitstelle prefix' => ['Leitstelle Nord', 'Nord'];
        yield 'leading Kreis prefix' => ['Kreis Groß-Gerau', 'Groß-Gerau'];
        yield 'parenthetical suffix' => ['Frankfurt (Main)', 'Frankfurt'];
        yield 'trailing dash Kreis suffix' => ['Main-Taunus - Kreis', 'Main-Taunus'];
        yield 'null' => [null, null];
        yield 'empty string' => ['', null];
        yield 'whitespace only' => ['   ', null];
        yield 'goettingen ivena prefix' => ['_Kommunale Regionalleitstelle Göttingen', 'Göttingen'];
        yield 'fuehrungsstab' => ['Frankfurt Führungsstab', 'Frankfurt'];
    }

    #[DataProvider('airwayProvider')]
    public function testNormalizeAssessmentAirway(?string $input, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeAssessmentAirway($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function airwayProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'prefix only' => ['A-', null];
        yield 'free' => ['A-Frei', 'free'];
        yield 'at risk, umlaut' => ['A-Gefährdet', 'risk'];
        yield 'at risk, transliterated' => ['a-gefaehrdet', 'risk'];
        yield 'intubated' => ['A-Intubiert', 'intubated'];
        yield 'A1-Frei' => ['A1-Frei', 'free'];
        yield 'A2-Gefährdet' => ['A2-Gefährdet', 'risk'];
        yield 'A3-Gesichert' => ['A3-Gesichert', 'intubated'];
        yield 'numbered prefix only' => ['A1-', null];
        yield 'critical airway' => ['A-Krit. Atemweg', 'critical'];
        yield 'unknown value is kept without prefix' => ['A-Tracheostoma', 'Tracheostoma'];
    }

    #[DataProvider('breathingProvider')]
    public function testNormalizeAssessmentBreathing(?string $input, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeAssessmentBreathing($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function breathingProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'prefix only' => ['B-', null];
        yield 'spontaneous' => ['B-Spontan', 'spontaneous'];
        yield 'respiratory insufficiency' => ['B-Resp. Insuff.', 'insufficient'];
        yield 'cpap' => ['B-CPAP', 'cpap'];
        yield 'niv' => ['B-NIV', 'niv'];
        yield 'B1-Unbeeinträchtigt' => ['B1-Unbeeinträchtigt', 'spontaneous'];
        yield 'B2-Beeinträchtigt' => ['B2-Beeinträchtigt', 'insufficient'];
        yield 'B3-NIV' => ['B3-NIV', 'niv'];
        yield 'B3-INV' => ['B3-INV', 'invasive'];
        yield 'invasive' => ['B-Invasiv', 'invasive'];
        yield 'unknown value is kept without prefix' => ['B-Sauerstoff', 'Sauerstoff'];
    }

    #[DataProvider('circulationProvider')]
    public function testNormalizeAssessmentCirculation(?string $input, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeAssessmentCirculation($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function circulationProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'prefix only' => ['C-', null];
        yield 'stable' => ['C-Stabil', 'stable'];
        yield 'stable under medication' => ['C-Stabil unter Med.', 'medication'];
        yield 'unstable' => ['C-Instabil', 'unstable'];
        yield 'C1-Stabil' => ['C1-Stabil', 'stable'];
        yield 'C2-Stabil nach Therapie' => ['C2-Stabil nach Therapie', 'medication'];
        yield 'C3-Katech.' => ['C3-Katech.', 'medication'];
        yield 'C4-Instabil unter Therapie' => ['C4-Instabil unter Therapie', 'unstable'];
        yield 'ongoing cpr' => ['C-Laufende Rea', 'cpr'];
        yield 'unknown value is kept without prefix' => ['C-Blutung', 'Blutung'];
    }

    #[DataProvider('disabilityProvider')]
    public function testNormalizeAssessmentDisability(?string $input, ?string $expected): void
    {
        $value = ExposedAllocationRowNormalization::normalizeAssessmentDisability($input);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function disabilityProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'prefix only' => ['D-', null];
        yield 'awake' => ['D-Wach', 'awake'];
        yield 'sedated' => ['D-Sediert', 'sedated'];
        yield 'anesthetized' => ['D-Narkotisiert', 'anesthetized'];
        yield 'D1-Wach' => ['D1-Wach', 'awake'];
        yield 'D2-Getrübt' => ['D2-Getrübt', 'gcs_below_15'];
        yield 'Bewusstlos' => ['Bewusstlos', 'gcs_below_9'];
        yield 'D4-Sed/Nark' => ['D4-Sed/Nark', 'anesthetized'];
        yield 'gcs below 15' => ['D-GCS <15', 'gcs_below_15'];
        yield 'gcs below 9' => ['D-GCS<9', 'gcs_below_9'];
        yield 'unknown value is kept without prefix' => ['D-Somnolent', 'Somnolent'];
    }
}
