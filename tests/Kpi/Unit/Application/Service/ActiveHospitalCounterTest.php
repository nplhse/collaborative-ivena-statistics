<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Unit\Application\Service;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Import\Application\Contracts\ImportCycleReaderInterface;
use App\Import\Application\Cycle\ImportCycleMonitor;
use App\Import\Application\Cycle\ImportCyclePolicy;
use App\Kpi\Application\Contract\RecentlyImportingHospitalsReaderInterface;
use App\Kpi\Application\Service\ActiveHospitalCounter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * #2656: active hospitals in the period 01.09.–29.11.2026 (Berlin), i.e. from 01.09. 00:00 up to 30.11. 00:00. A
 * hospital counts when it delivered in the period or was not late at the start of 01.09. Rhythm deadlines (ADR 051):
 * monthly late after 90 days, quarterly after 182, yearly after 545. A derived cycle is late after 3 cycles (at least
 * 30 days). Without an assessment, a successful import in the 30 days before 01.09. (02.08.–31.08.) counts.
 */
#[CoversClass(ActiveHospitalCounter::class)]
#[CoversClass(ImportCycleMonitor::class)]
final class ActiveHospitalCounterTest extends TestCase
{
    private const string FROM = '2026-09-01';
    private const string TO_EXCLUSIVE = '2026-11-30';

    /**
     * @param list<string> $imports    upload times of completed allocation imports
     * @param list<string> $kpiSuccess days with a successful import in `kpi_daily`
     */
    #[DataProvider('provideHospitals')]
    public function testHospitalIsActiveInThePeriod(array $imports, ?SubmissionRhythm $rhythm, array $kpiSuccess, bool $expected): void
    {
        $counter = $this->counter([1 => ['imports' => $imports, 'rhythm' => $rhythm, 'kpiSuccess' => $kpiSuccess]]);

        self::assertSame($expected ? 1 : 0, $counter->countInPeriod($this->berlin(self::FROM), $this->berlin(self::TO_EXCLUSIVE)));
    }

    /**
     * @return iterable<string, array{list<string>, ?SubmissionRhythm, list<string>, bool}>
     */
    public static function provideHospitals(): iterable
    {
        yield 'monthly, last import 15.07., 47 full days before 01.09.: delayed, not late' => [['2026-07-15 09:00'], SubmissionRhythm::Monthly, [], true];
        yield 'monthly, last import 15.05., 108 full days before 01.09.: late, no delivery' => [['2026-05-15 09:00'], SubmissionRhythm::Monthly, [], false];
        yield 'monthly, late at the start, delivery on 10.11.' => [['2026-05-15 09:00', '2026-11-10 09:00'], SubmissionRhythm::Monthly, [], true];
        yield 'quarterly, last import 15.03., 169 full days: not late' => [['2026-03-15 09:00'], SubmissionRhythm::Quarterly, [], true];
        yield 'quarterly, last import 15.02., 197 full days: late' => [['2026-02-15 09:00'], SubmissionRhythm::Quarterly, [], false];
        yield 'yearly, last import 15.03.2025, 534 full days: not late' => [['2025-03-15 09:00'], SubmissionRhythm::Yearly, [], true];
        yield 'yearly, last import 01.03.2025, 548 full days: late' => [['2025-03-01 09:00'], SubmissionRhythm::Yearly, [], false];
        yield 'derived cycle of 31 days, last import 01.06., 91 full days: within 93' => [['2026-03-01 09:00', '2026-04-01 09:00', '2026-05-01 09:00', '2026-06-01 09:00'], null, [], true];
        yield 'derived cycle of 31 days, last import 01.05., 122 full days: beyond 93' => [['2026-02-01 09:00', '2026-03-01 09:00', '2026-04-01 09:00', '2026-05-01 09:00'], null, [], false];
        yield 'no assessment, successful import on 10.08.' => [['2026-08-10 09:00'], null, ['2026-08-10'], true];
        yield 'no assessment, successful import on 20.07., before the 30 days' => [['2026-07-20 09:00'], null, ['2026-07-20'], false];
        yield 'no assessment and no import at all' => [[], null, [], false];
        yield 'late, delivery at the first moment of the period' => [['2026-05-15 09:00', '2026-09-01 00:00'], SubmissionRhythm::Monthly, [], true];
        yield 'late, delivery on the last day of the period' => [['2026-05-15 09:00', '2026-11-29 23:59'], SubmissionRhythm::Monthly, [], true];
        yield 'late, delivery on the first day after the period' => [['2026-05-15 09:00', '2026-11-30 00:00'], SubmissionRhythm::Monthly, [], false];
    }

    public function testEachHospitalIsCountedOnce(): void
    {
        $counter = $this->counter([
            // Not late at the start and delivered in the period.
            1 => ['imports' => ['2026-08-15 09:00', '2026-10-01 09:00'], 'rhythm' => SubmissionRhythm::Monthly, 'kpiSuccess' => []],
            // Without assessment by the fallback and delivered in the period.
            2 => ['imports' => ['2026-08-20 09:00', '2026-10-01 09:00'], 'rhythm' => null, 'kpiSuccess' => ['2026-08-20', '2026-10-01']],
            // Late, no delivery.
            3 => ['imports' => ['2026-01-10 09:00'], 'rhythm' => SubmissionRhythm::Monthly, 'kpiSuccess' => []],
        ]);

        self::assertSame(2, $counter->countInPeriod($this->berlin(self::FROM), $this->berlin(self::TO_EXCLUSIVE)));
    }

    /**
     * @param array<int, array{imports: list<string>, rhythm: ?SubmissionRhythm, kpiSuccess: list<string>}> $hospitals
     */
    private function counter(array $hospitals): ActiveHospitalCounter
    {
        $reader = new readonly class($hospitals) implements ImportCycleReaderInterface, RecentlyImportingHospitalsReaderInterface {
            /**
             * @param array<int, array{imports: list<string>, rhythm: ?SubmissionRhythm, kpiSuccess: list<string>}> $hospitals
             */
            public function __construct(private array $hospitals)
            {
            }

            public function completedAllocationImports(\DateTimeImmutable $since, ?\DateTimeImmutable $until = null): array
            {
                $result = [];
                foreach ($this->hospitals as $id => $hospital) {
                    $times = array_values(array_filter(
                        array_map(static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable($time, new \DateTimeZone('Europe/Berlin')), $hospital['imports']),
                        static fn (\DateTimeImmutable $time): bool => $time >= $since && (!$until instanceof \DateTimeImmutable || $time < $until),
                    ));
                    if ([] !== $times) {
                        $result[$id] = $times;
                    }
                }

                return $result;
            }

            public function chosenRhythms(?\DateTimeImmutable $until = null): array
            {
                $result = [];
                foreach ($this->hospitals as $id => $hospital) {
                    if (null !== $hospital['rhythm']) {
                        $before = $this->completedAllocationImports(new \DateTimeImmutable('2000-01-01'), $until)[$id] ?? [];
                        $result[$id] = ['rhythm' => $hospital['rhythm'], 'lastImport' => [] === $before ? null : max($before)];
                    }
                }

                return $result;
            }

            public function participatingHospitalIdsWithSuccessfulImportLast30Days(): array
            {
                throw new \LogicException('Not used for a period.');
            }

            public function participatingHospitalIdsWithSuccessfulImportBetween(\DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
            {
                $ids = [];
                foreach ($this->hospitals as $id => $hospital) {
                    foreach ($hospital['kpiSuccess'] as $day) {
                        if ($day >= $from->format('Y-m-d') && $day < $toExclusive->format('Y-m-d')) {
                            $ids[] = $id;

                            break;
                        }
                    }
                }

                return $ids;
            }
        };

        return new ActiveHospitalCounter(
            new ImportCycleMonitor($reader, new ImportCyclePolicy(), new MockClock('2026-12-17 12:00:00')),
            $reader,
        );
    }

    private function berlin(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('Europe/Berlin'));
    }
}
