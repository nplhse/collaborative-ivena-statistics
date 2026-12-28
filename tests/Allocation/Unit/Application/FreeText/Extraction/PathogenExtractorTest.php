<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Extraction;

use App\Allocation\Application\FreeText\Extraction\PathogenExtractor;
use App\Allocation\Domain\Enum\Pathogen;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pathogen rules of ADR 054 on invented texts.
 */
final class PathogenExtractorTest extends TestCase
{
    /**
     * @param list<string> $expected pathogen codes
     */
    #[DataProvider('mentions')]
    public function testFindsThePathogensOfThePositiveList(string $text, array $expected): void
    {
        self::assertSame($expected, $this->codes($text));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function mentions(): iterable
    {
        yield 'COVID' => ['Covid-19 positiv', ['covid']];
        yield 'Corona' => ['Corona', ['covid']];
        yield 'SARS-CoV-2' => ['SARS-CoV-2 nachgewiesen', ['covid']];
        yield 'CoV' => ['CoV pos.', ['covid']];
        yield 'Influenza' => ['Influenza A', ['influenza']];
        yield 'RSV' => ['RSV', ['rsv']];
        yield 'MRSA' => ['MRSA im Nasenabstrich', ['mrsa']];
        yield 'VRE plural' => ['VREs', ['vre']];
        yield 'ESBL' => ['ESBL', ['esbl']];
        yield 'C. diff' => ['C. diff', ['cdiff']];
        yield 'Clostridien' => ['Clostridien', ['cdiff']];
        yield 'Clostridioides difficile' => ['Clostridioides difficile', ['cdiff']];
        yield 'Norovirus' => ['Norovirus', ['noro']];
        yield 'TBC' => ['offene Tuberkulose', ['tbc']];
        yield 'Pseudomonas' => ['Pseudomonas aeruginosa', ['pseudomonas']];
        yield 'Krätze' => ['Krätze', ['scabies']];
        yield 'Skabies' => ['Skabies', ['scabies']];
        yield 'Gürtelrose' => ['Gürtelrose', ['vzv']];
        yield 'Varizellen' => ['Varizellen', ['vzv']];
        yield 'Scharlach' => ['Scharlach', ['strep_a']];
        yield 'Strep. A' => ['Strep. A', ['strep_a']];
        yield 'Kopfläuse' => ['Kopfläuse', ['lice']];
        yield 'Masern' => ['Masern', ['measles']];
        yield 'Meningokokken' => ['Meningokokken', ['meningococci']];
        yield 'Keuchhusten' => ['Keuchhusten', ['pertussis']];
        yield 'Mpox' => ['Mpox', ['mpox']];
        yield 'Salmonellen' => ['Salmonellen', ['salmonella']];
        yield 'Rotavirus' => ['Rotavirus', ['rotavirus']];
        yield 'Adenoviren' => ['Adenoviren', ['adenovirus']];
        yield 'Legionellen' => ['Legionellen', ['legionella']];
        yield 'EHEC' => ['EHEC', ['ehec']];
        yield 'MRGN with class in front' => ['3MRGN', ['mrgn3']];
        yield 'MRGN with class behind' => ['MRGN 4', ['mrgn4']];
        yield 'MRGN with hyphen' => ['4-MRGN', ['mrgn4']];
        yield 'MRGN without class' => ['MRGN', ['mrgn']];
        yield 'several, unique, in enum order' => ['VRE, Covid, Corona, 3MRGN', ['covid', 'mrgn3', 'vre']];
        yield 'suspected' => ['V.a. Influenza', ['influenza']];
        yield 'history' => ['Z.n. MRSA', ['mrsa']];
        yield 'not inside a word' => ['Rotation des Arms, Masernimpfung', []];
        yield 'C19 is not counted' => ['C19', []];
        yield 'TB alone is not counted' => ['TB', []];
        yield 'Grippe is not counted' => ['Grippe', []];
    }

    /**
     * @param list<string> $expected pathogen codes
     */
    #[DataProvider('negations')]
    public function testDropsANegatedPartOfASentence(string $text, array $expected): void
    {
        self::assertSame($expected, $this->codes($text));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function negations(): iterable
    {
        yield 'neg. with comma' => ['MRSA neg., VRE pos.', ['vre']];
        yield 'kein' => ['kein Covid', []];
        yield 'keine' => ['keine Isolation, Noro', ['noro']];
        yield 'ohne' => ['ohne MRSA', []];
        yield 'negativ' => ['Influenza negativ; RSV', ['rsv']];
        yield 'Ausschluss' => ['Ausschluss TBC', []];
        yield 'sentence end' => ['Kein ESBL. MRSA bekannt', ['mrsa']];
        yield 'new line' => ["kein VRE\nMRSA", ['mrsa']];
    }

    #[DataProvider('excluded')]
    public function testNeverStoresTheExclusionList(string $text): void
    {
        $findings = new PathogenExtractor()->extract($text);

        self::assertSame([], $findings->pathogens);
        self::assertFalse($findings->unknownCandidate);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function excluded(): iterable
    {
        yield 'HIV positive' => ['HIV positiv'];
        yield 'AIDS' => ['AIDS'];
        yield 'hepatitis' => ['Hepatitis C'];
        yield 'hep. B' => ['Hep. B positiv'];
        yield 'HBV' => ['HBV'];
        yield 'HCV' => ['Isolation wegen HCV'];
    }

    public function testKeepsOtherPathogensNextToAnExcludedOne(): void
    {
        self::assertSame(['mrsa'], $this->codes('Hepatitis C und MRSA'));
    }

    #[DataProvider('candidates')]
    public function testFlagsAnInfectionPatternWithAnUnknownWord(string $text, bool $expected): void
    {
        self::assertSame($expected, new PathogenExtractor()->extract($text)->unknownCandidate);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function candidates(): iterable
    {
        yield 'isolation because of' => ['Isolation wegen Fantasiekeim', true];
        yield 'isolated with' => ['isoliert bei Blubberella', true];
        yield 'germ' => ['Keim: Fantasiekeim', true];
        yield 'positive' => ['Fantasiekeim positiv', true];
        yield 'known pathogen positive' => ['Covid positiv', false];
        yield 'known pathogen in pattern' => ['Isolation wegen MRSA', false];
        yield 'stop word' => ['Schnelltest positiv', false];
        yield 'negated' => ['Fantasiekeim negativ', false];
        yield 'no pattern' => ['Fantasiekeim', false];
        yield 'short word' => ['AB positiv', false];
    }

    /**
     * @return list<string>
     */
    private function codes(string $text): array
    {
        return array_map(
            static fn (Pathogen $pathogen): string => $pathogen->value,
            new PathogenExtractor()->extract($text)->pathogens,
        );
    }
}
