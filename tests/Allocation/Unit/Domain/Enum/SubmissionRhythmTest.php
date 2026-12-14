<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubmissionRhythmTest extends TestCase
{
    /**
     * Monthly up to 45 days (monthly "delayed" deadline), quarterly up to 182 days (quarterly "late" deadline),
     * yearly above (ADR 051).
     */
    #[DataProvider('cycleProvider')]
    public function testSuggestsTheRhythmThatFitsTheObservedCycle(int $days, SubmissionRhythm $expected): void
    {
        self::assertSame($expected, SubmissionRhythm::suggestedForCycle($days));
    }

    /**
     * @return array<string, array{int, SubmissionRhythm}>
     */
    public static function cycleProvider(): array
    {
        return [
            'weekly' => [7, SubmissionRhythm::Monthly],
            'monthly' => [31, SubmissionRhythm::Monthly],
            'last monthly day' => [45, SubmissionRhythm::Monthly],
            'first quarterly day' => [46, SubmissionRhythm::Quarterly],
            'quarterly' => [91, SubmissionRhythm::Quarterly],
            'last quarterly day' => [182, SubmissionRhythm::Quarterly],
            'first yearly day' => [183, SubmissionRhythm::Yearly],
            'yearly' => [365, SubmissionRhythm::Yearly],
        ];
    }
}
