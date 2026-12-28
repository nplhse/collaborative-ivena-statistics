<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\ListAllocationsQuery;
use App\Allocation\UI\Http\DTO\AllocationQueryParametersDTO;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Infrastructure\Pagination\CursorCodec;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Keyset paging of the allocation list, two rows per page (#1348).
 *
 * Fixture, created in this order (so the ids rise from A to E):
 *
 * | allocation | arrival at       | age |
 * |------------|------------------|-----|
 * | A          | 2026-03-01 10:00 | 30  |
 * | B          | 2026-03-01 10:00 | 30  |
 * | C          | 2026-03-01 10:00 | 41  |
 * | D          | 2026-03-01 09:00 | 52  |
 * | E          | 2026-03-01 08:00 | 52  |
 *
 * Newest first, equal arrival times by id: C, B, A, D, E. Age ascending, equal ages by id: A, B, C, D, E.
 * A cursor points at the row a page starts after (forward) or ends before (backward).
 */
#[ShareSetUpBeforeClassChanges]
final class ListAllocationsQueryPaginationTest extends DatabaseKernelTestCase
{
    use CreatesDataForTheClass;

    private const string TEN = '2026-03-01 10:00:00';

    private static int $administratorId = 0;

    /** @var array<string, int> label => allocation id */
    private static array $ids = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::createDataForTheClass(static function (): void {
            self::seed();
        });
    }

    /**
     * @param (\Closure(CursorCodec, array<string, int>): string)|null $cursor   null for the first page
     * @param list<string>                                             $expected
     */
    #[DataProvider('pageProvider')]
    public function testACursorSelectsThePage(string $sortBy, string $orderBy, ?\Closure $cursor, array $expected, bool $hasNext, bool $hasPrevious): void
    {
        $administrator = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, self::$administratorId);
        self::assertInstanceOf(User::class, $administrator);
        $paginator = self::getContainer()->get(ListAllocationsQuery::class)->getPaginator(
            new AllocationQueryParametersDTO(limit: 2, cursor: $cursor?->__invoke(new CursorCodec(), self::$ids), orderBy: $orderBy, sortBy: $sortBy),
            $administrator,
        );

        self::assertSame(
            ['rows' => $expected, 'next' => $hasNext, 'previous' => $hasPrevious, 'total' => 5],
            ['rows' => $this->labels($paginator->getItems()), 'next' => $paginator->hasNext(), 'previous' => $paginator->hasPrevious(), 'total' => $paginator->getResultCount()?->count],
        );
    }

    /**
     * @return array<string, array{sortBy: string, orderBy: string, cursor: (\Closure(CursorCodec, array<string, int>): string)|null, expected: list<string>, hasNext: bool, hasPrevious: bool}>
     */
    public static function pageProvider(): array
    {
        $arrival = static fn (string $time): string => new \DateTimeImmutable($time)->format(\DateTimeInterface::ATOM);

        return [
            'the first page' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => null,
                'expected' => ['C', 'B'], 'hasNext' => true, 'hasPrevious' => false,
            ],
            'forward over equal arrival times by id' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('arrivalAt', 'desc', $arrival(self::TEN), $ids['B'], true),
                'expected' => ['A', 'D'], 'hasNext' => true, 'hasPrevious' => true,
            ],
            'the last page' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('arrivalAt', 'desc', $arrival('2026-03-01 09:00:00'), $ids['D'], true),
                'expected' => ['E'], 'hasNext' => false, 'hasPrevious' => true,
            ],
            'back from the last page' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('arrivalAt', 'desc', $arrival('2026-03-01 08:00:00'), $ids['E'], false),
                'expected' => ['A', 'D'], 'hasNext' => true, 'hasPrevious' => true,
            ],
            'back to the first page' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('arrivalAt', 'desc', $arrival(self::TEN), $ids['A'], false),
                'expected' => ['C', 'B'], 'hasNext' => true, 'hasPrevious' => false,
            ],
            'back to a short first page refills it' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('arrivalAt', 'desc', $arrival(self::TEN), $ids['B'], false),
                'expected' => ['C', 'B'], 'hasNext' => true, 'hasPrevious' => false,
            ],
            'age ascending, the first page' => [
                'sortBy' => 'age', 'orderBy' => 'asc',
                'cursor' => null,
                'expected' => ['A', 'B'], 'hasNext' => true, 'hasPrevious' => false,
            ],
            'age ascending forward' => [
                'sortBy' => 'age', 'orderBy' => 'asc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('age', 'asc', 30, $ids['B'], true),
                'expected' => ['C', 'D'], 'hasNext' => true, 'hasPrevious' => true,
            ],
            'age ascending backward' => [
                'sortBy' => 'age', 'orderBy' => 'asc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('age', 'asc', 52, $ids['D'], false),
                'expected' => ['B', 'C'], 'hasNext' => true, 'hasPrevious' => true,
            ],
            'an invalid cursor starts over' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => 'not-a-valid-cursor',
                'expected' => ['C', 'B'], 'hasNext' => true, 'hasPrevious' => false,
            ],
            'a cursor of another sort order starts over' => [
                'sortBy' => 'arrivalAt', 'orderBy' => 'desc',
                'cursor' => static fn (CursorCodec $codec, array $ids): string => $codec->encode('age', 'asc', 30, $ids['B'], true),
                'expected' => ['C', 'B'], 'hasNext' => true, 'hasPrevious' => false,
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function labels(array $rows): array
    {
        $labels = array_flip(self::$ids);

        return array_map(static fn (array $row): string => $labels[(int) $row['id']], $rows);
    }

    private static function seed(): void
    {
        $administrator = UserFactory::createOne(['username' => 'list-paging-admin', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        self::$administratorId = (int) $administrator->getId();
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'North', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $base = [
            'hospital' => $hospital,
            'import' => ImportFactory::createOne(['name' => 'North import', 'hospital' => $hospital, 'createdBy' => $administrator]),
            'state' => $state,
            'dispatchArea' => $area,
            'department' => DepartmentFactory::createOne(['name' => 'Cardiology']),
            'speciality' => SpecialityFactory::createOne(['name' => 'Internal']),
            'assignment' => AssignmentFactory::createOne(['name' => 'Rescue']),
            'indicationRaw' => IndicationRawFactory::createOne(['name' => 'Raw indication']),
            'createdAt' => new \DateTimeImmutable('2026-03-01 07:00:00'),
        ];

        self::$ids['A'] = (int) AllocationFactory::createOne([...$base, 'arrivalAt' => new \DateTimeImmutable(self::TEN), 'age' => 30])->getId();
        self::$ids['B'] = (int) AllocationFactory::createOne([...$base, 'arrivalAt' => new \DateTimeImmutable(self::TEN), 'age' => 30])->getId();
        self::$ids['C'] = (int) AllocationFactory::createOne([...$base, 'arrivalAt' => new \DateTimeImmutable(self::TEN), 'age' => 41])->getId();
        self::$ids['D'] = (int) AllocationFactory::createOne([...$base, 'arrivalAt' => new \DateTimeImmutable('2026-03-01 09:00:00'), 'age' => 52])->getId();
        self::$ids['E'] = (int) AllocationFactory::createOne([...$base, 'arrivalAt' => new \DateTimeImmutable('2026-03-01 08:00:00'), 'age' => 52])->getId();
    }
}
