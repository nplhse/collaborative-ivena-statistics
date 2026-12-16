<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Extraction;

use App\Allocation\Application\FreeText\Extraction\ReferringTermExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The strong referral pattern of ADR 054 (section 7) on invented texts and places.
 */
final class ReferringTermExtractorTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testFindsTheTermsAfterAStrongPattern(string $text, array $expected): void
    {
        self::assertSame($expected, new ReferringTermExtractor()->extract($text));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        yield 'aus KH' => ['Pat. aus KH Musterstadt', ['musterstadt']];
        yield 'von Klinikum' => ['Übernahme von Klinikum Beispielheim', ['beispielheim']];
        yield 'aus dem Krankenhaus' => ['aus dem Krankenhaus Nordtal', ['nordtal']];
        yield 'aus der Klinik' => ['aus der Klinik Am Waldrand', ['am waldrand']];
        yield 'abbreviated article' => ['aus d. KH Musterstadt', ['musterstadt']];
        yield 'dot after KH' => ['aus KH. Musterstadt', ['musterstadt']];
        yield 'hyphen after KH' => ['aus KH-Musterstadt', ['musterstadt']];
        yield 'abbreviation dots removed' => ['aus KH St. Beispiel', ['st beispiel']];
        yield 'hyphenated word kept' => ['aus Klinikum Nord-Süd-Tal', ['nord-süd-tal']];
        yield 'at most three words' => ['aus KH Bad Muster an der Tal', ['bad muster an']];
        yield 'stop word ends the term' => ['aus KH Musterstadt nach Herzkatheter', ['musterstadt']];
        yield 'transfer word ends the term' => ['von KH Musterstadt verlegt', ['musterstadt']];
        yield 'comma ends the term' => ['aus KH Musterstadt, kreislaufstabil', ['musterstadt']];
        yield 'digit ends the term' => ['aus KH MST 2 Etage', ['mst']];
        yield 'quotes removed' => ['aus KH „Musterstadt“', ['musterstadt']];
        yield 'two terms' => ['aus KH Musterstadt, zuvor von Klinik Nordtal', ['musterstadt', 'nordtal']];
        yield 'same term once' => ['aus KH MST; Rückfrage aus KH MST', ['mst']];
        yield 'nothing after the keyword' => ['Verlegung aus KH', []];
        yield 'only a stop word after the keyword' => ['aus KH nach Rücksprache', []];
        yield 'town without pattern' => ['Musterstadt, Klinikum', []];
        yield 'keyword inside a word' => ['aus Klinikverbund Musterstadt', []];
        yield 'other preposition' => ['zum KH Musterstadt', []];
        yield 'word ending in aus' => ['Haus KH Musterstadt', []];
    }

    public function testCutsVeryLongTerms(): void
    {
        $word = str_repeat('a', 100);

        $terms = new ReferringTermExtractor()->extract('aus KH '.$word.' '.$word);

        self::assertSame([mb_substr($word.' '.$word, 0, ReferringTermExtractor::MAX_LENGTH)], $terms);
    }
}
