<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Extraction;

use App\Allocation\Application\Contracts\FreeTextNotesReaderInterface;
use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionPreview;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use PHPUnit\Framework\TestCase;

final class FreeTextExtractionPreviewTest extends TestCase
{
    /**
     * Invented texts: 'MTK 3-83-1, 3-82-1' (two call signs, one with code), 'liegend' (none), 'WM 3-83' (short form),
     * 'MB 382' (compact form).
     * Expected: 4 filled texts, 3 with a call sign, 1 with several; 4 occurrences, 3 with a regional code (MTK, WM,
     * MB), 3 distinct codes, none with 10 or more; forms full 2, short 1, compact 1; types RTW 2 (3-83-1, 3-83),
     * NEF 1 (3-82-1), unknown 1 (382).
     */
    public function testCountsWhatWouldBeExtracted(): void
    {
        $reader = new class implements FreeTextNotesReaderInterface {
            #[\Override]
            public function filledNotes(): iterable
            {
                yield 'MTK 3-83-1, 3-82-1';
                yield 'liegend';
                yield 'WM 3-83';
                yield 'MB 382';
            }
        };

        $summary = new FreeTextExtractionPreview($reader, new FreeTextFactExtractor())->run();

        self::assertSame(4, $summary->filledTexts);
        self::assertSame(3, $summary->textsWithCallSign);
        self::assertSame(1, $summary->textsWithSeveralCallSigns);
        self::assertSame(4, $summary->occurrences);
        self::assertSame(3, $summary->occurrencesWithRegionCode);
        self::assertSame(3, $summary->distinctRegionCodes());
        self::assertSame(0, $summary->frequentRegionCodes());
        self::assertSame(['full' => 2, 'short' => 1, 'compact' => 1], $summary->byForm);
        self::assertSame(['rtw' => 2, 'nef' => 1, 'ktw' => 0, 'itw' => 0, 'naw' => 0, 'rth' => 0, 'unknown' => 1], $summary->byProposedType);
    }
}
