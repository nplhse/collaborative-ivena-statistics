<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Query\Catalog;

use App\Allocation\Application\DTO\CatalogMappedRawTerm;
use App\Allocation\Application\DTO\CatalogQualityWarning;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\Catalog\CatalogIndicationNormalizationQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Fixture: raw terms mapped to "Herzinfarkt" and one mapped elsewhere.
 *
 * | raw term        | target       | status       | as primary | as secondary |
 * |-----------------|--------------|--------------|------------|--------------|
 * | STEMI           | Herzinfarkt  | matched      | 3          | 1            |
 * | STEMI Verdacht  | Herzinfarkt  | needs_review | 0          | 0            |
 * | Herzinfarkt neu | Herzinfarkt  | unreviewed   | 1          | 0            |
 * | Schlaganfall    | Schlaganfall | matched      | 1          | 0            |
 */
#[ResetDatabase]
final class CatalogIndicationNormalizationQueryTest extends KernelTestCase
{
    use Factories;

    private IndicationNormalized $heartAttack;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->seed();
    }

    public function testListsTheMappedRawTermsByNameWithTheirOccurrences(): void
    {
        $summary = $this->query()->forTarget((int) $this->heartAttack->getId());

        self::assertSame(
            ['Herzinfarkt neu' => 1, 'STEMI' => 4, 'STEMI Verdacht' => 0],
            array_combine(
                array_map(static fn (CatalogMappedRawTerm $raw): string => $raw->name, $summary->raws),
                array_map(static fn (CatalogMappedRawTerm $raw): int => $raw->occurrenceCount, $summary->raws),
            ),
            'primary and secondary uses both count',
        );
        self::assertSame('2026-01-02 10:00', $summary->raws[1]->reviewedAt?->format('Y-m-d H:i'));
        self::assertNull($summary->raws[0]->reviewedAt);
    }

    public function testCountsTheRawTermsPerReviewStatus(): void
    {
        $summary = $this->query()->forTarget((int) $this->heartAttack->getId());

        self::assertSame(3, $summary->synonymCount());
        self::assertSame(1, $summary->matchedCount());
        self::assertSame(2, $summary->openCount());
    }

    public function testOpenRawTermsLinkToTheirSegmentOfTheReviewTool(): void
    {
        $summary = $this->query()->forTarget((int) $this->heartAttack->getId());

        self::assertSame(
            [
                'needs_review_for_target' => [1, '/tools/indication-review?segment=needs_review'],
                'unreviewed_for_target' => [1, '/tools/indication-review?segment=unreviewed'],
            ],
            array_combine(
                array_map(static fn (CatalogQualityWarning $warning): string => $warning->id, $summary->warnings),
                array_map(static fn (CatalogQualityWarning $warning): array => [$warning->count, $warning->actionUrl], $summary->warnings),
            ),
        );
    }

    public function testATargetWithoutRawTermsHasNoSynonymsAndNoWarnings(): void
    {
        $unused = IndicationNormalizedFactory::createOne(['name' => 'Unused']);

        $summary = $this->query()->forTarget((int) $unused->getId());

        self::assertSame([], $summary->raws);
        self::assertSame([], $summary->warnings);
    }

    private function seed(): void
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'North', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        ImportFactory::createOne(['hospital' => $hospital]);
        AssignmentFactory::createOne(['name' => 'Rettungsdienst']);
        DepartmentFactory::createOne(['name' => 'Innere']);
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);

        $this->heartAttack = IndicationNormalizedFactory::createOne(['name' => 'Herzinfarkt']);
        $stroke = IndicationNormalizedFactory::createOne(['name' => 'Schlaganfall']);
        $stemi = $this->raw(101, 'STEMI', $this->heartAttack, IndicationRawReviewStatus::Matched, '2026-01-02 10:00:00');
        $this->raw(102, 'STEMI Verdacht', $this->heartAttack, IndicationRawReviewStatus::NeedsReview);
        $new = $this->raw(103, 'Herzinfarkt neu', $this->heartAttack, IndicationRawReviewStatus::Unreviewed);
        $strokeRaw = $this->raw(104, 'Schlaganfall', $stroke, IndicationRawReviewStatus::Matched, '2026-01-02 10:00:00');

        AllocationFactory::createMany(3, ['indicationRaw' => $stemi]);
        AllocationFactory::createOne(['indicationRaw' => $new]);
        AllocationFactory::createOne(['indicationRaw' => $strokeRaw, 'secondaryIndicationRaw' => $stemi]);
    }

    private function raw(int $code, string $name, IndicationNormalized $target, IndicationRawReviewStatus $status, ?string $reviewedAt = null): IndicationRaw
    {
        return IndicationRawFactory::createOne([
            'code' => $code,
            'name' => $name,
            'target' => $target,
            'reviewStatus' => $status,
            'reviewedAt' => null === $reviewedAt ? null : new \DateTimeImmutable($reviewedAt),
        ]);
    }

    private function query(): CatalogIndicationNormalizationQuery
    {
        return self::getContainer()->get(CatalogIndicationNormalizationQuery::class);
    }
}
