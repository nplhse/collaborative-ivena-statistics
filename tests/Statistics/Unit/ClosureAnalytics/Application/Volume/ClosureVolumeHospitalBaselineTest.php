<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Volume;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeHospitalBaseline;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceCalendar;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceConfig;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceSelector;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeStratum;
use App\Tests\Statistics\Support\ClosureVolumeReferenceFixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Reference of the hospital denominator (#1013): every calendar month uses the four weeks before its first day and
 * the four weeks after its last day. Measured hour: Tuesday 2 June 2026, 10:00–11:00 (SK1). Reference Tuesdays:
 * 5, 12, 19, 26 May before June and 7, 14, 21, 28 July after it.
 */
final class ClosureVolumeHospitalBaselineTest extends TestCase
{
    use ClockSensitiveTrait;
    use ClosureVolumeReferenceFixtures;

    private const array BEFORE = ['2026-05-05', '2026-05-12', '2026-05-19', '2026-05-26'];
    private const array AFTER = ['2026-07-07', '2026-07-14', '2026-07-21', '2026-07-28'];

    public function testEachMonthUsesTheWeeksBeforeAndAfterIt(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-09-01 12:00:00'));

        // 4 × 2 before and 4 × 6 after: 32 allocations in 8 slots, so 4.0 expected.
        $measured = $this->measure($this->counts(self::BEFORE, 2) + $this->counts(self::AFTER, 6), [...self::BEFORE, ...self::AFTER]);

        self::assertEqualsWithDelta(4.0, $measured['expected'] ?? -1.0, 0.0001);
    }

    public function testTheMonthItselfStaysOutOfItsReference(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-09-01 12:00:00'));
        $june = ['2026-06-09', '2026-06-16'];

        $measured = $this->measure(
            $this->counts(self::BEFORE, 2) + $this->counts(self::AFTER, 6) + $this->counts($june, 100),
            [...self::BEFORE, ...self::AFTER, ...$june],
        );

        self::assertEqualsWithDelta(4.0, $measured['expected'] ?? -1.0, 0.0001);
    }

    public function testAFirstMonthWithoutEarlierDataTakesTheWeeksAfterIt(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-09-01 12:00:00'));

        // Before #1013 the reference lay only before the period and was empty here: 0 expected.
        $measured = $this->measure($this->counts(self::AFTER, 6), self::AFTER);

        self::assertEqualsWithDelta(6.0, $measured['expected'] ?? -1.0, 0.0001);
    }

    public function testHoursThatHaveNotEndedYetStayOutOfTheReference(): void
    {
        // On 15 July only the Tuesdays 7 and 14 July have passed: (4 × 2 + 2 × 6) / 6 slots.
        self::mockTime(new \DateTimeImmutable('2026-07-15 12:00:00'));

        $measured = $this->measure($this->counts(self::BEFORE, 2) + $this->counts(self::AFTER, 6), [...self::BEFORE, ...self::AFTER]);

        self::assertEqualsWithDelta(20 / 6, $measured['expected'] ?? -1.0, 0.0001);
    }

    public function testHospitalBaselineSumsAllUrgenciesOfTheStratum(): void
    {
        $baseline = new ClosureVolumeHospitalBaseline(
            new ClosureVolumeReferenceConfig(8, 0, 4),
            new ClosureVolumeReferenceCalendar(),
            $this->selector(4),
        );
        $counts = $this->hospitalCounts(4);
        foreach ($this->hospitalCounts(2) as $key => $count) {
            $counts['2'.substr($key, 1)] = $count;
        }

        $measured = $baseline->measure(
            new \DateTimeImmutable('2026-06-02 10:00:00'),
            new \DateTimeImmutable('2026-06-02 11:00:00'),
            $counts,
            $this->coveredAround('2026-06-02'),
            ClosureVolumeStratum::All,
        );

        // Urgency 1 expects 4 and urgency 2 expects 2 per Tuesday 10:00; urgency 3 has a zero reference.
        self::assertEqualsWithDelta(6.0, $measured['expected'] ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(6.0, $measured['observed'] ?? 0.0, 0.0001);
        self::assertFalse($measured['partial']);
    }

    public function testHospitalBaselineKeepsEachHospitalSeparateBeforeTheShare(): void
    {
        $baseline = new ClosureVolumeHospitalBaseline(
            new ClosureVolumeReferenceConfig(8, 0, 4),
            new ClosureVolumeReferenceCalendar(),
            $this->selector(4),
        );
        $first = $baseline->measure(
            new \DateTimeImmutable('2026-06-02 10:00:00'),
            new \DateTimeImmutable('2026-06-02 11:00:00'),
            $this->hospitalCounts(4),
            $this->coveredAround('2026-06-02'),
            ClosureVolumeStratum::Sk1,
        );
        $second = $baseline->measure(
            new \DateTimeImmutable('2026-06-02 10:00:00'),
            new \DateTimeImmutable('2026-06-02 11:00:00'),
            $this->hospitalCounts(8),
            $this->coveredAround('2026-06-02'),
            ClosureVolumeStratum::Sk1,
        );

        self::assertEqualsWithDelta(4.0, $first['expected'] ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(8.0, $second['expected'] ?? 0.0, 0.0001);
        self::assertEqualsWithDelta(12.0, ($first['expected'] ?? 0.0) + ($second['expected'] ?? 0.0), 0.0001);
    }

    /**
     * @param array<string, int> $counts
     * @param list<string>       $coveredDays
     *
     * @return array{expected: ?float, observed: ?float, partial: bool}
     */
    private function measure(array $counts, array $coveredDays): array
    {
        $config = new ClosureVolumeReferenceConfig(4, 4, 4);
        $baseline = new ClosureVolumeHospitalBaseline($config, new ClosureVolumeReferenceCalendar(), new ClosureVolumeReferenceSelector($config));

        return $baseline->measure(
            new \DateTimeImmutable('2026-06-02 10:00:00'),
            new \DateTimeImmutable('2026-06-02 11:00:00'),
            $counts,
            array_fill_keys([...$coveredDays, '2026-06-02'], true),
            ClosureVolumeStratum::Sk1,
        );
    }

    /**
     * @param list<string> $days
     *
     * @return array<string, int>
     */
    private function counts(array $days, int $count): array
    {
        $counts = [];
        foreach ($days as $day) {
            $counts['1|base|'.$day.' 10:00:00'] = $count;
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    private function hospitalCounts(int $count): array
    {
        $counts = [];
        for ($week = 1; $week <= 4; ++$week) {
            $day = new \DateTimeImmutable('2026-06-02')->modify(sprintf('-%d weeks', $week))->format('Y-m-d');
            $counts['1|base|'.$day.' 10:00:00'] = $count;
        }
        $counts['1|base|2026-06-02 10:00:00'] = $count;

        return $counts;
    }

    /**
     * @return array<string, true>
     */
    private function coveredAround(string $day): array
    {
        $covered = [$day => true];
        for ($week = 1; $week <= 4; ++$week) {
            $covered[new \DateTimeImmutable($day)->modify(sprintf('-%d weeks', $week))->format('Y-m-d')] = true;
        }

        return $covered;
    }
}
