<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Domain\Enum\IndicationRawReviewWorklistSegment;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\Allocation\UI\Http\DTO\IndicationRawReviewWorklistQueryDTO;
use App\Tests\Support\Pagination\PaginatesQueries;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\UX\Pagination\NumberedPaginationInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class IndicationRawReviewWorklistRepositoryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use PaginatesQueries;

    private IndicationRawRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = self::getContainer()->get(IndicationRawRepository::class);
    }

    #[DataProvider('segmentProvider')]
    public function testASegmentListsOnlyTheRawTermsOfItsStatus(IndicationRawReviewWorklistSegment $segment, string $expected): void
    {
        IndicationRawFactory::createOne(['code' => 801, 'name' => 'Open Raw']);
        IndicationRawFactory::createOne(['code' => 802, 'name' => 'Matched Raw', 'reviewStatus' => IndicationRawReviewStatus::Matched]);
        IndicationRawFactory::createOne([
            'code' => 807,
            'name' => 'Needs Review Raw',
            'target' => IndicationNormalizedFactory::createOne(['code' => 807, 'name' => 'Needs Norm']),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $names = $this->names(new IndicationRawReviewWorklistQueryDTO(segment: $segment));

        self::assertSame([$expected], $names);
    }

    /**
     * @return array<string, array{segment: IndicationRawReviewWorklistSegment, expected: string}>
     */
    public static function segmentProvider(): array
    {
        return [
            'unreviewed' => ['segment' => IndicationRawReviewWorklistSegment::Unreviewed, 'expected' => 'Open Raw'],
            'matched' => ['segment' => IndicationRawReviewWorklistSegment::Matched, 'expected' => 'Matched Raw'],
            'needs review' => ['segment' => IndicationRawReviewWorklistSegment::NeedsReview, 'expected' => 'Needs Review Raw'],
        ];
    }

    public function testProposalsCanBeSortedByTheirFirstMatchNewestFirst(): void
    {
        $target = IndicationNormalizedFactory::createOne(['code' => 820, 'name' => 'Target']);
        foreach (['Older proposal' => '2026-06-01 08:00:00', 'Newer proposal' => '2026-06-15 08:00:00'] as $name => $firstMatchedAt) {
            IndicationRawFactory::createOne(['name' => $name, 'target' => $target, 'firstMatchedAt' => new \DateTimeImmutable($firstMatchedAt), 'reviewStatus' => IndicationRawReviewStatus::NeedsReview]);
        }

        $names = $this->names(new IndicationRawReviewWorklistQueryDTO(orderBy: 'desc', sortBy: 'firstMatchedAt', segment: IndicationRawReviewWorklistSegment::NeedsReview));

        self::assertSame(['Newer proposal', 'Older proposal'], $names);
    }

    public function testTheNewSegmentListsOpenRawTermsOfTheLast30Days(): void
    {
        self::mockTime('2026-07-01 12:00:00');
        IndicationRawFactory::createOne(['code' => 811, 'name' => 'Too old', 'createdAt' => new \DateTimeImmutable('2026-06-01 11:59:59')]);
        IndicationRawFactory::createOne(['code' => 812, 'name' => 'Exactly 30 days', 'createdAt' => new \DateTimeImmutable('2026-06-01 12:00:00')]);
        IndicationRawFactory::createOne(['code' => 813, 'name' => 'Already matched', 'createdAt' => new \DateTimeImmutable('2026-06-20 08:00:00'), 'reviewStatus' => IndicationRawReviewStatus::Matched]);
        IndicationRawFactory::createOne([
            'code' => 814,
            'name' => 'Proposed',
            'createdAt' => new \DateTimeImmutable('2026-06-25 08:00:00'),
            'target' => IndicationNormalizedFactory::createOne(['code' => 814, 'name' => 'Proposed Norm']),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $names = $this->names(new IndicationRawReviewWorklistQueryDTO(orderBy: 'desc', segment: IndicationRawReviewWorklistSegment::New));

        self::assertSame(['Proposed', 'Exactly 30 days'], $names, 'newest first');
    }

    public function testGetReviewWorklistPaginatorSearchFiltersByName(): void
    {
        IndicationRawFactory::createOne(['code' => 803, 'name' => 'Alpha indication']);
        IndicationRawFactory::createOne(['code' => 804, 'name' => 'Beta indication']);

        $paginator = $this->paginateWorklist(
            new IndicationRawReviewWorklistQueryDTO(
                search: 'alpha',
                segment: IndicationRawReviewWorklistSegment::Open,
            ),
        );

        self::assertSame(1, $paginator->getTotalItems());
    }

    public function testFindNextInWorklistReturnsNextAfterCursor(): void
    {
        $first = IndicationRawFactory::createOne([
            'code' => 805,
            'name' => 'First Raw',
            'createdAt' => new \DateTimeImmutable('2026-01-01'),
        ]);
        $second = IndicationRawFactory::createOne([
            'code' => 806,
            'name' => 'Second Raw',
            'createdAt' => new \DateTimeImmutable('2026-01-02'),
        ]);

        $next = $this->repository->findNextInWorklist(
            new IndicationRawReviewWorklistQueryDTO(segment: IndicationRawReviewWorklistSegment::Unreviewed),
            $first->getId(),
        );

        self::assertNotNull($next);
        self::assertSame($second->getId(), $next->getId());
    }

    /**
     * @return list<string>
     */
    private function names(IndicationRawReviewWorklistQueryDTO $query): array
    {
        /** @var list<IndicationRaw> $raws */
        $raws = $this->repository->reviewWorklistQuery($query)->getQuery()->getResult();

        return array_map(static fn (IndicationRaw $raw): string => (string) $raw->getName(), $raws);
    }

    /**
     * @return NumberedPaginationInterface<mixed>
     */
    private function paginateWorklist(IndicationRawReviewWorklistQueryDTO $query): NumberedPaginationInterface
    {
        return $this->paginateQuery($this->repository->reviewWorklistQuery($query));
    }
}
