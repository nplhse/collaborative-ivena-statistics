<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Resolver;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Enum\AssessmentAirway;
use App\Allocation\Domain\Enum\AssessmentBreathing;
use App\Allocation\Domain\Enum\AssessmentCirculation;
use App\Allocation\Domain\Enum\AssessmentDisability;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Infrastructure\Resolver\AllocationAssessmentResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class AllocationAssessmentResolverTest extends TestCase
{
    private AllocationAssessmentResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new AllocationAssessmentResolver(new NullLogger(), new MockClock('2026-03-15 10:00:00', 'UTC'));
    }

    public function testSupportsReturnsFalseForEmptyStringFields(): void
    {
        $dto = new AllocationRowDTO();
        $dto->assessmentAirway = '';

        $supports = $this->resolver->supports(new Allocation(), $dto);

        self::assertFalse($supports);
    }

    public function testSupportsReturnsTrueForAbcdPrefixPlaceholders(): void
    {
        $supports = $this->resolver->supports(new Allocation(), $this->placeholderDto());

        self::assertTrue($supports);
    }

    public function testApplyDoesNotAttachAssessmentWhenFieldsAreEmptyStrings(): void
    {
        $dto = new AllocationRowDTO();
        $dto->assessmentAirway = '';
        $dto->assessmentBreathing = '';
        $dto->assessmentCirculation = '';
        $dto->assessmentDisability = '';

        $allocation = new Allocation();

        $this->resolver->apply($allocation, $dto);

        self::assertNull($allocation->getAssessment());
    }

    public function testApplyDoesNotAttachAssessmentForAbcdPrefixPlaceholders(): void
    {
        $allocation = new Allocation();

        $this->resolver->apply($allocation, $this->placeholderDto());

        self::assertNull($allocation->getAssessment());
    }

    public function testApplyAttachesAssessmentWhenAllFieldsAreValid(): void
    {
        $dto = new AllocationRowDTO();
        $dto->assessmentAirway = 'free';
        $dto->assessmentBreathing = 'spontaneous';
        $dto->assessmentCirculation = 'stable';
        $dto->assessmentDisability = 'awake';

        $allocation = new Allocation();

        $this->resolver->apply($allocation, $dto);

        $assessment = $allocation->getAssessment();
        self::assertNotNull($assessment);
        self::assertSame(AssessmentAirway::FREE, $assessment->getAirway());
        self::assertSame(AssessmentBreathing::SPONTANEOUS, $assessment->getBreathing());
        self::assertSame(AssessmentCirculation::STABLE, $assessment->getCirculation());
        self::assertSame(AssessmentDisability::AWAKE, $assessment->getDisability());
        self::assertEquals(new \DateTimeImmutable('2026-03-15 10:00:00', new \DateTimeZone('UTC')), $assessment->getCreatedAt());
    }

    public function testApplyAttachesAssessmentForPreviouslyUnmappedNormalizedValues(): void
    {
        $dto = new AllocationRowDTO();
        $dto->assessmentAirway = 'critical';
        $dto->assessmentBreathing = 'insufficient';
        $dto->assessmentCirculation = 'unstable';
        $dto->assessmentDisability = 'gcs_below_15';

        $allocation = new Allocation();

        $this->resolver->apply($allocation, $dto);

        $assessment = $allocation->getAssessment();
        self::assertNotNull($assessment);
        self::assertSame(AssessmentAirway::CRITICAL_AIRWAY, $assessment->getAirway());
        self::assertSame(AssessmentBreathing::INSUFFICIENT, $assessment->getBreathing());
        self::assertSame(AssessmentCirculation::UNSTABLE, $assessment->getCirculation());
        self::assertSame(AssessmentDisability::GCS_BELOW_15, $assessment->getDisability());
    }

    private function placeholderDto(): AllocationRowDTO
    {
        $dto = new AllocationRowDTO();
        $dto->assessmentAirway = 'A-';
        $dto->assessmentBreathing = 'B-';
        $dto->assessmentCirculation = 'C-';
        $dto->assessmentDisability = 'D-';

        return $dto;
    }
}
