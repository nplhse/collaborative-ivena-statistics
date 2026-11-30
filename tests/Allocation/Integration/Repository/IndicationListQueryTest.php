<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Repository\IndicationNormalizedRepository;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\Allocation\UI\Http\DTO\IndicationQueryParametersDTO;
use App\Allocation\UI\Http\DTO\IndicationRawReviewWorklistQueryDTO;
use App\Allocation\UI\Twig\IndicationNormalizedListColumns;
use App\Allocation\UI\Twig\IndicationRawListColumns;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Sorting and search of the indication lists and the review worklist (#1348). `occurrence` and `rawCount` are covered
 * by IndicationListSortingTest, `lastChange` by HospitalAndIndicationListLastChangeSortTest.
 *
 * Fixture, created in this order; every sort key orders it differently from the name:
 *
 * |                  | Alpha        | Bravo        | Charlie      |
 * |------------------|--------------|--------------|--------------|
 * | code             | 30           | 10           | 20           |
 * | review status    | unreviewed   | needs_review | unreviewed   |
 * | reviewed at      | 2026-06-02   | 2026-06-03   | 2026-06-01   |
 * | first matched at | 2026-05-03   | 2026-05-01   | 2026-05-02   |
 * | created at       | 2026-04-02   | 2026-04-03   | 2026-04-01   |
 *
 * All three are open, so the worklist shows them too. Alpha and Charlie share their status; the id decides.
 */
#[ResetDatabase]
final class IndicationListQueryTest extends KernelTestCase
{
    use Factories;

    /** @var array<string, list<string>> ascending order per sort key; descending is the reverse */
    private const array ASCENDING = [
        'code' => ['Bravo', 'Charlie', 'Alpha'],
        'name' => ['Alpha', 'Bravo', 'Charlie'],
        'reviewStatus' => ['Bravo', 'Alpha', 'Charlie'],
        'reviewedAt' => ['Charlie', 'Alpha', 'Bravo'],
        'firstMatchedAt' => ['Bravo', 'Charlie', 'Alpha'],
        'createdAt' => ['Charlie', 'Alpha', 'Bravo'],
    ];

    /** The normalized list shares these keys and the codes and names of the fixture. */
    private const array NORMALIZED_KEYS = ['code', 'name'];

    private const array COVERED_ELSEWHERE = ['occurrence', 'rawCount', 'lastChange'];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testEverySortKeyOfTheRawListHasACase(): void
    {
        self::assertEqualsCanonicalizing(
            array_values(array_diff(IndicationRawListColumns::SORT_KEYS, self::COVERED_ELSEWHERE)),
            array_keys(self::ASCENDING),
        );
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('rawSortProvider')]
    public function testASortKeyOrdersTheRawList(string $sortBy, string $orderBy, array $expected): void
    {
        $this->seedRaw();

        self::assertSame($expected, $this->rawNames(new IndicationQueryParametersDTO(orderBy: $orderBy, sortBy: $sortBy, type: 'raw')));
    }

    /**
     * @return iterable<string, array{sortBy: string, orderBy: string, expected: list<string>}>
     */
    public static function rawSortProvider(): iterable
    {
        foreach (self::ASCENDING as $sortBy => $ascending) {
            yield $sortBy.' ascending' => ['sortBy' => $sortBy, 'orderBy' => 'asc', 'expected' => $ascending];
            yield $sortBy.' descending' => ['sortBy' => $sortBy, 'orderBy' => 'desc', 'expected' => array_reverse($ascending)];
        }
    }

    /**
     * The worklist knows the date, name and code keys, but not the review status.
     *
     * @param list<string> $expected
     */
    #[DataProvider('worklistSortProvider')]
    public function testASortKeyOrdersTheWorklist(string $sortBy, string $orderBy, array $expected): void
    {
        $this->seedRaw();

        /** @var list<IndicationRaw> $raws */
        $raws = self::getContainer()->get(IndicationRawRepository::class)
            ->reviewWorklistQuery(new IndicationRawReviewWorklistQueryDTO(orderBy: $orderBy, sortBy: $sortBy))
            ->getQuery()
            ->getResult();

        self::assertSame($expected, array_map(static fn (IndicationRaw $raw): string => (string) $raw->getName(), $raws));
    }

    /**
     * @return iterable<string, array{sortBy: string, orderBy: string, expected: list<string>}>
     */
    public static function worklistSortProvider(): iterable
    {
        foreach (self::rawSortProvider() as $name => $case) {
            if ('reviewStatus' !== $case['sortBy']) {
                yield $name => $case;
            }
        }
    }

    public function testTheRawListSearchesInTheName(): void
    {
        $this->seedRaw();

        self::assertSame(['Charlie'], $this->rawNames(new IndicationQueryParametersDTO(search: 'ARL', type: 'raw')));
    }

    public function testEverySortKeyOfTheNormalizedListHasACase(): void
    {
        self::assertSame(self::NORMALIZED_KEYS, array_values(array_diff(IndicationNormalizedListColumns::SORT_KEYS, self::COVERED_ELSEWHERE)));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('normalizedSortProvider')]
    public function testASortKeyOrdersTheNormalizedList(string $sortBy, string $orderBy, array $expected): void
    {
        $this->seedNormalized();

        self::assertSame($expected, $this->normalizedNames(new IndicationQueryParametersDTO(orderBy: $orderBy, sortBy: $sortBy)));
    }

    /**
     * @return iterable<string, array{sortBy: string, orderBy: string, expected: list<string>}>
     */
    public static function normalizedSortProvider(): iterable
    {
        foreach (self::NORMALIZED_KEYS as $sortBy) {
            $ascending = self::ASCENDING[$sortBy];
            yield $sortBy.' ascending' => ['sortBy' => $sortBy, 'orderBy' => 'asc', 'expected' => $ascending];
            yield $sortBy.' descending' => ['sortBy' => $sortBy, 'orderBy' => 'desc', 'expected' => array_reverse($ascending)];
        }
    }

    public function testTheNormalizedListSearchesInTheName(): void
    {
        $this->seedNormalized();

        self::assertSame(['Bravo'], $this->normalizedNames(new IndicationQueryParametersDTO(search: 'rav')));
    }

    /**
     * @return list<string>
     */
    private function rawNames(IndicationQueryParametersDTO $query): array
    {
        /** @var list<IndicationRaw> $raws */
        $raws = self::getContainer()->get(IndicationRawRepository::class)->listQuery($query)->getQuery()->getResult();

        return array_map(static fn (IndicationRaw $raw): string => (string) $raw->getName(), $raws);
    }

    /**
     * @return list<string>
     */
    private function normalizedNames(IndicationQueryParametersDTO $query): array
    {
        /** @var list<IndicationNormalized> $indications */
        $indications = self::getContainer()->get(IndicationNormalizedRepository::class)->listQuery($query)->getQuery()->getResult();

        return array_map(static fn (IndicationNormalized $indication): string => (string) $indication->getName(), $indications);
    }

    private function seedRaw(): void
    {
        $rows = [
            'Alpha' => [30, IndicationRawReviewStatus::Unreviewed, '2026-06-02', '2026-05-03', '2026-04-02'],
            'Bravo' => [10, IndicationRawReviewStatus::NeedsReview, '2026-06-03', '2026-05-01', '2026-04-03'],
            'Charlie' => [20, IndicationRawReviewStatus::Unreviewed, '2026-06-01', '2026-05-02', '2026-04-01'],
        ];
        foreach ($rows as $name => [$code, $status, $reviewedAt, $firstMatchedAt, $createdAt]) {
            IndicationRawFactory::createOne([
                'name' => $name,
                'code' => $code,
                'reviewStatus' => $status,
                'reviewedAt' => new \DateTimeImmutable($reviewedAt),
                'firstMatchedAt' => new \DateTimeImmutable($firstMatchedAt),
                'createdAt' => new \DateTimeImmutable($createdAt),
            ]);
        }
    }

    private function seedNormalized(): void
    {
        foreach (['Alpha' => 30, 'Bravo' => 10, 'Charlie' => 20] as $name => $code) {
            IndicationNormalizedFactory::createOne(['name' => $name, 'code' => $code]);
        }
    }
}
