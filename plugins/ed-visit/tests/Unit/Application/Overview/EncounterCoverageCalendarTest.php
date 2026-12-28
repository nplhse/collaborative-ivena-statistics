<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Application\Overview;

use App\Shared\Application\DataCoverage\CoverageGap;
use Cois\Plugin\EdVisit\Application\Overview\EncounterCoverageCalendar;
use Cois\Plugin\EdVisit\Application\Overview\EncounterCoverageMonth;
use PHPUnit\Framework\TestCase;

final class EncounterCoverageCalendarTest extends TestCase
{
    public function testEachMonthFromTheFirstVisitToTheCurrentMonthHasAState(): void
    {
        $calendar = $this->calendar(['2025-11-01' => 7, '2026-02-01' => 3], '2026-04-15');

        self::assertSame(
            ['2025-11 covered 7', '2025-12 gap 0', '2026-01 gap 0', '2026-02 covered 3', '2026-03 not-delivered 0', '2026-04 in-progress 0'],
            $this->months($calendar),
        );
    }

    public function testVisitsAfterTheCurrentMonthExtendTheCalendar(): void
    {
        self::assertSame(['2026-01 in-progress 2', '2026-02 gap 0', '2026-03 covered 1'], $this->months($this->calendar(['2026-01-01' => 2, '2026-03-01' => 1], '2026-01-31')));
    }

    public function testConsecutiveMonthsWithoutVisitsAreOneGap(): void
    {
        $gaps = $this->calendar(['2025-09-01' => 1, '2026-01-01' => 1, '2026-03-01' => 1], '2026-06-15')->gaps();

        self::assertSame(
            [['2025-10-01', '2025-12-31', 31 + 30 + 31], ['2026-02-01', '2026-02-28', 28]],
            array_map(static fn (CoverageGap $gap): array => [$gap->firstDay->format('Y-m-d'), $gap->lastDay->format('Y-m-d'), $gap->days], $gaps),
            'The months after the last visit are no gap.',
        );
    }

    public function testNoVisitsHaveNoMonths(): void
    {
        self::assertSame([], $this->calendar([], '2026-01-01')->months);
    }

    /**
     * @param array<string, int> $visits
     */
    private function calendar(array $visits, string $now): EncounterCoverageCalendar
    {
        return EncounterCoverageCalendar::fromVisits(array_map(static fn (int $count): array => ['ems' => $count - 1, 'self' => 1], $visits), new \DateTimeImmutable($now));
    }

    /**
     * @return list<string>
     */
    private function months(EncounterCoverageCalendar $calendar): array
    {
        return array_map(static fn (EncounterCoverageMonth $month): string => \sprintf('%s %s %d', $month->month->format('Y-m'), $month->state->value, $month->visits), $calendar->months);
    }
}
