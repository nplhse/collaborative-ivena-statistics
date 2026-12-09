<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query\FreeText;

use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextGrouping;
use App\Allocation\Infrastructure\Query\FreeText\FreeTextFillQuery;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class FreeTextFillQueryTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /**
     * Fixture: NULL, '', three spaces, and filled notes of 3, 10, 11, 254 and 255 characters.
     * Expected: 8 allocations, 1 NULL, 2 blank, 5 filled; lengths 1-10: 2 (3 and 10), 11-25: 1, 201-254: 1, 255: 1.
     */
    public function testCountsFillRateAndLengthBuckets(): void
    {
        self::bootKernel();
        $this->createFreeTextBase();
        $this->allocationWithNotes(null);
        $this->allocationWithNotes('');
        $this->allocationWithNotes('   ');
        $this->allocationWithNotes('abc');
        $this->allocationWithNotes(str_repeat('x', 10));
        $this->allocationWithNotes(str_repeat('x', 11));
        $this->allocationWithNotes(str_repeat('y', 254));
        $this->allocationWithNotes(str_repeat('z', 255));

        $result = $this->query()->fetch(new FreeTextEvaluationScope());

        self::assertSame([
            'total' => [
                'rows' => 8,
                'null' => 1,
                'blank' => 2,
                'filled' => 5,
                'lengths' => ['1-10' => 2, '11-25' => 1, '26-50' => 0, '51-100' => 0, '101-200' => 0, '201-254' => 1, '255 (max)' => 1],
            ],
        ], $result);
    }

    /**
     * Fixture: hospital A with one filled note in May and one NULL in June, hospital B with one filled note in May.
     * Expected by hospital: A 2 rows/1 filled, B 1 row/1 filled; by month: 2026-05 2 filled, 2026-06 1 NULL;
     * limited to hospital B and to June: nothing for B in June.
     */
    public function testGroupsByHospitalAndMonthAndFiltersTheScope(): void
    {
        self::bootKernel();
        [$a, $b] = $this->createFreeTextBase(2);
        $june = ['createdAt' => new \DateTimeImmutable('2026-06-02 08:00:00'), 'arrivalAt' => new \DateTimeImmutable('2026-06-02 08:20:00')];
        $this->allocationWithNotes('abc', ['hospital' => $a]);
        $this->allocationWithNotes(null, ['hospital' => $a, ...$june]);
        $this->allocationWithNotes('abcd', ['hospital' => $b]);

        $byHospital = $this->query()->fetch(new FreeTextEvaluationScope(grouping: FreeTextGrouping::HOSPITAL));
        self::assertSame(2, $byHospital[(string) $a->getId()]['rows']);
        self::assertSame(1, $byHospital[(string) $a->getId()]['filled']);
        self::assertSame(1, $byHospital[(string) $b->getId()]['rows']);
        self::assertSame(1, $byHospital[(string) $b->getId()]['filled']);

        $byMonth = $this->query()->fetch(new FreeTextEvaluationScope(grouping: FreeTextGrouping::MONTH));
        self::assertSame(['2026-05', '2026-06'], array_keys($byMonth));
        self::assertSame(2, $byMonth['2026-05']['filled']);
        self::assertSame(1, $byMonth['2026-06']['null']);

        $limited = $this->query()->fetch(new FreeTextEvaluationScope(
            [(int) $b->getId()],
            new \DateTimeImmutable('2026-06-01 00:00:00'),
            new \DateTimeImmutable('2026-07-01 00:00:00'),
        ));
        self::assertSame([], $limited);

        $mayOnly = $this->query()->fetch(new FreeTextEvaluationScope(
            [],
            new \DateTimeImmutable('2026-05-01 00:00:00'),
            new \DateTimeImmutable('2026-06-01 00:00:00'),
        ));
        self::assertSame(2, $mayOnly['total']['rows']);
    }

    private function query(): FreeTextFillQuery
    {
        return self::getContainer()->get(FreeTextFillQuery::class);
    }
}
