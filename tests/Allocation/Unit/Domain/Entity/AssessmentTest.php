<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Domain\Enum\AssessmentAirway;
use App\Allocation\Domain\Enum\AssessmentBreathing;
use App\Allocation\Domain\Enum\AssessmentCirculation;
use App\Allocation\Domain\Enum\AssessmentDisability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssessmentTest extends TestCase
{
    public function testCompleteAssessmentIsValidAndListsAllFourValues(): void
    {
        $assessment = $this->assessment(
            AssessmentAirway::AT_RISK,
            AssessmentBreathing::CPAP,
            AssessmentCirculation::UNSTABLE,
            AssessmentDisability::GCS_BELOW_9,
        );

        self::assertTrue($assessment->isValid());
        self::assertSame('A: risk B: cpap C: unstable D: gcs_below_9', (string) $assessment);
    }

    public function testSettersKeepTheValues(): void
    {
        $createdAt = new \DateTimeImmutable('2026-02-03 04:05:06');

        $assessment = $this->assessment(
            AssessmentAirway::FREE,
            AssessmentBreathing::SPONTANEOUS,
            AssessmentCirculation::STABLE,
            AssessmentDisability::AWAKE,
        );
        $assessment->setCreatedAt($createdAt);

        self::assertNull($assessment->getId());
        self::assertSame(AssessmentAirway::FREE, $assessment->getAirway());
        self::assertSame(AssessmentBreathing::SPONTANEOUS, $assessment->getBreathing());
        self::assertSame(AssessmentCirculation::STABLE, $assessment->getCirculation());
        self::assertSame(AssessmentDisability::AWAKE, $assessment->getDisability());
        self::assertSame($createdAt, $assessment->getCreatedAt());
    }

    /**
     * One missing value makes the assessment invalid; the text shows "-" in its place.
     */
    #[DataProvider('missingValueProvider')]
    public function testMissingValueMakesTheAssessmentInvalid(
        ?AssessmentAirway $airway,
        ?AssessmentBreathing $breathing,
        ?AssessmentCirculation $circulation,
        ?AssessmentDisability $disability,
        string $expectedText,
    ): void {
        $assessment = $this->assessment($airway, $breathing, $circulation, $disability);

        self::assertFalse($assessment->isValid());
        self::assertSame($expectedText, (string) $assessment);
    }

    /**
     * @return iterable<string, array{?AssessmentAirway, ?AssessmentBreathing, ?AssessmentCirculation, ?AssessmentDisability, string}>
     */
    public static function missingValueProvider(): iterable
    {
        yield 'airway missing' => [null, AssessmentBreathing::SPONTANEOUS, AssessmentCirculation::STABLE, AssessmentDisability::AWAKE, 'A: - B: spontaneous C: stable D: awake'];
        yield 'breathing missing' => [AssessmentAirway::FREE, null, AssessmentCirculation::STABLE, AssessmentDisability::AWAKE, 'A: free B: - C: stable D: awake'];
        yield 'circulation missing' => [AssessmentAirway::FREE, AssessmentBreathing::SPONTANEOUS, null, AssessmentDisability::AWAKE, 'A: free B: spontaneous C: - D: awake'];
        yield 'disability missing' => [AssessmentAirway::FREE, AssessmentBreathing::SPONTANEOUS, AssessmentCirculation::STABLE, null, 'A: free B: spontaneous C: stable D: -'];
        yield 'all missing' => [null, null, null, null, 'A: - B: - C: - D: -'];
    }

    private function assessment(
        ?AssessmentAirway $airway,
        ?AssessmentBreathing $breathing,
        ?AssessmentCirculation $circulation,
        ?AssessmentDisability $disability,
    ): Assessment {
        $assessment = new Assessment();
        $assessment->setAirway($airway);
        $assessment->setBreathing($breathing);
        $assessment->setCirculation($circulation);
        $assessment->setDisability($disability);

        return $assessment;
    }
}
