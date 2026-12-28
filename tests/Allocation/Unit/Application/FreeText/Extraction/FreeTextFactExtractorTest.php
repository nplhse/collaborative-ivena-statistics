<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Extraction;

use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use PHPUnit\Framework\TestCase;

final class FreeTextFactExtractorTest extends TestCase
{
    public function testMissingOrBlankTextIsNotExtracted(): void
    {
        $extractor = new FreeTextFactExtractor();

        self::assertNull($extractor->extract(null));
        self::assertNull($extractor->extract(''));
        self::assertNull($extractor->extract("  \t "));
    }

    public function testFilledTextWithoutFactsGivesEmptyFacts(): void
    {
        $facts = new FreeTextFactExtractor()->extract('Patient kommt liegend');

        self::assertNotNull($facts);
        self::assertSame([], $facts->callSigns);
    }

    public function testFilledTextGivesCallSigns(): void
    {
        $facts = new FreeTextFactExtractor()->extract('MTK 3-83-1, 3-82-1');

        self::assertNotNull($facts);
        self::assertCount(2, $facts->callSigns);
        self::assertSame('MTK', $facts->callSigns[0]->regionCode);
        self::assertSame('3-82-1', $facts->callSigns[1]->callSign);
    }

    public function testFilledTextGivesPathogens(): void
    {
        $facts = new FreeTextFactExtractor()->extract('MTK 3-83-1, VRE, Covid, Isolation wegen Fantasiekeim');

        self::assertNotNull($facts);
        self::assertSame(['covid', 'vre'], $facts->pathogenCodes());
        self::assertTrue($facts->unknownPathogen);
    }

    public function testFilledTextGivesReferringTerms(): void
    {
        $facts = new FreeTextFactExtractor()->extract('aus KH Musterstadt, MTK 3-83-1');

        self::assertNotNull($facts);
        self::assertSame(['musterstadt'], $facts->referringTerms);
    }
}
