<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Infrastructure\Import;

use Cois\Plugin\EdVisit\Infrastructure\Import\VisitReplacement;
use PHPUnit\Framework\TestCase;

/**
 * Which visits of an `ed_visit` reprocess count as "the same" visit with a changed fingerprint (ADR 050, E5): exactly
 * one visit of a case key left the file and exactly one new row with it arrived.
 */
final class VisitReplacementTest extends TestCase
{
    public function testOneLeftAndOneArrivedWithTheSameCaseKeyIsAReplacement(): void
    {
        $pairing = VisitReplacement::pair(
            ['fp-a' => ['encounterId' => 11, 'caseKey' => 'A'], 'fp-b' => ['encounterId' => 12, 'caseKey' => 'B']],
            ['fp-a2' => 'A', 'fp-z' => 'Z'],
        );

        // A: 1 left, 1 arrived → replacement. B: left without a new row → removed as today. Z: new case → new encounter.
        self::assertSame(['replacements' => ['fp-a2' => 11], 'ambiguous' => []], $pairing);
    }

    public function testSeveralOnOneSideAreAmbiguous(): void
    {
        $pairing = VisitReplacement::pair(
            [
                'fp-a' => ['encounterId' => 11, 'caseKey' => 'A'],
                'fp-b1' => ['encounterId' => 13, 'caseKey' => 'B'],
                'fp-b2' => ['encounterId' => 12, 'caseKey' => 'B'],
            ],
            ['fp-a1' => 'A', 'fp-a2' => 'A', 'fp-b3' => 'B'],
        );

        // A: 1 left, 2 arrived. B: 2 left, 1 arrived. Both ambiguous; the old encounters are listed, sorted.
        self::assertSame(['replacements' => [], 'ambiguous' => [11, 12, 13]], $pairing);
    }

    public function testNothingLeftNothingToPair(): void
    {
        self::assertSame(['replacements' => [], 'ambiguous' => []], VisitReplacement::pair([], ['fp-a' => 'A']));
    }
}
