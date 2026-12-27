<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Hospital\ShortName;

use App\Allocation\Application\Hospital\ShortName\ShortNameMatcher;
use App\Allocation\Application\Hospital\ShortName\ShortNameMatchOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShortNameMatcherTest extends TestCase
{
    /** Invented catalog: ids 1–4. */
    private const array CATALOG = [
        1 => 'Klinikum Nordstadt',
        2 => 'Kreiskrankenhaus Südstadt',
        3 => 'St. Marien Krankenhaus Weststadt',
        4 => 'St. Marien Krankenhaus Oststadt',
    ];

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function wordsProvider(): iterable
    {
        yield 'lower case, single spaces' => ['  Klinikum   NORDSTADT ', ['klinikum', 'nordstadt']];
        yield 'umlaut folded' => ['Kreiskrankenhaus Südstadt', ['kreiskrankenhaus', 'sudstadt']];
        yield 'lost umlaut written as ue' => ['Kreiskrankenhaus Suedstadt', ['kreiskrankenhaus', 'sudstadt']];
        yield 'punctuation removed, duplicates once' => ['St.-Marien (St. Marien)', ['st', 'marien']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('wordsProvider')]
    public function testWordsAreFoldedForComparison(string $name, array $expected): void
    {
        self::assertSame($expected, ShortNameMatcher::words($name));
    }

    public function testCatalogNameFoundInOwnFilesIsAssigned(): void
    {
        $match = new ShortNameMatcher()->match('klinikum nordstadt', self::CATALOG, [1]);

        self::assertSame(ShortNameMatchOutcome::Assigned, $match->outcome);
        self::assertSame(1, $match->assignedHospitalId());
        self::assertSame(1.0, $match->bestScore);
    }

    public function testShorterSpellingIsAssignedByAClearMargin(): void
    {
        // {kreiskrankenhaus, sudstadt} vs {ksk, sudstadt}: 2·1/(2+2) = 0.5; all other catalog names share no word.
        $match = new ShortNameMatcher()->match('KSK Südstadt', self::CATALOG, [2]);

        self::assertSame(ShortNameMatchOutcome::Assigned, $match->outcome);
        self::assertSame(2, $match->assignedHospitalId());
        self::assertSame(0.5, $match->bestScore);
        self::assertSame(0.0, $match->secondScore);
    }

    public function testNameWithoutSimilarCatalogNameStaysUnassigned(): void
    {
        // {klinik, am, see} shares no word with any catalog name.
        $match = new ShortNameMatcher()->match('Klinik am See', self::CATALOG, [1]);

        self::assertSame(ShortNameMatchOutcome::NotSimilar, $match->outcome);
        self::assertNull($match->assignedHospitalId());
    }

    public function testNameAsSimilarToTwoHospitalsStaysUnassigned(): void
    {
        // {st, marien, krankenhaus} vs each St. Marien hospital: 2·3/(3+4) ≈ 0.86 for both, no margin.
        $match = new ShortNameMatcher()->match('St. Marien Krankenhaus', self::CATALOG, [3]);

        self::assertSame(ShortNameMatchOutcome::Ambiguous, $match->outcome);
        self::assertNull($match->assignedHospitalId());
        self::assertSame($match->bestScore, $match->secondScore);
    }

    public function testMarginBelowMinimumStaysUnassigned(): void
    {
        // {marien, klinik, nord, ost} vs {marien, klinik, nord}: 2·3/(4+3) ≈ 0.857; vs {marien, klinik}: 2·2/(4+2) ≈ 0.667.
        $catalog = [5 => 'Marien Klinik Nord', 6 => 'Marien Klinik'];

        $match = new ShortNameMatcher()->match('Marien Klinik Nord Ost', $catalog, [5]);

        self::assertSame(ShortNameMatchOutcome::Ambiguous, $match->outcome);
        self::assertSame(5, $match->bestHospitalId);
        self::assertEqualsWithDelta(0.19, $match->bestScore - $match->secondScore, 0.001);
    }

    public function testCatalogNameFoundOnlyInFilesOfAnotherHospitalStaysUnassigned(): void
    {
        $match = new ShortNameMatcher()->match('Klinikum Nordstadt', self::CATALOG, [2]);

        self::assertSame(ShortNameMatchOutcome::NotInOwnFiles, $match->outcome);
        self::assertSame(1, $match->bestHospitalId);
        self::assertTrue($match->isCatalogName());
        self::assertNull($match->assignedHospitalId());
    }

    /**
     * @return iterable<string, array{string, bool, bool}> name, hospital 2 has names, accepted for hospital 2
     */
    public static function onlyNameProvider(): iterable
    {
        yield 'first name, resembles no hospital' => ['Klinik am See', false, true];
        yield 'further name, resembles no hospital' => ['Klinik am See', true, false];
        yield 'further name, clearly this hospital' => ['KSK Südstadt', true, true];
        yield 'first name, clearly another hospital' => ['KH Nordstadt', false, false];
        // Words shared with 3 and 4: 1.0 and 0.75, exactly the name of 3.
        yield 'first name, catalog name of another hospital' => ['St. Marien Krankenhaus Weststadt', false, false];
    }

    #[DataProvider('onlyNameProvider')]
    public function testTheOnlyNameOfAFileIsAcceptedUnlessItDoesNotFit(string $name, bool $hasNames, bool $accepted): void
    {
        self::assertSame($accepted, new ShortNameMatcher()->match($name, self::CATALOG, [2])->acceptsOnlyNameOf(2, $hasNames));
    }
}
