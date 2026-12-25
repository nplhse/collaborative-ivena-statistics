<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use App\Shared\Application\DataCoverage\CoverageState;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The data coverage of a longer period: one row per year, one cell per month.
 * See docs/03-development/twig-components.md#data-coverage.
 *
 * @phpstan-type Month array{month: \DateTimeInterface, state: CoverageState, description: string, count?: int|null}
 */
#[AsTwigComponent(name: 'CoverageMonthGrid', template: '@Shared/components/CoverageMonthGrid.html.twig')]
final class CoverageMonthGrid
{
    /** Colour steps of the volume. */
    private const int LEVELS = 4;

    /** The one tone of a grid without counts. */
    private const int LEVEL_WITHOUT_COUNTS = 3;

    /** Names the grid for screen readers. */
    public string $label = '';

    /**
     * The months in chronological order. With `count`, covered months are shaded relative to the busiest month.
     *
     * @var list<Month>
     */
    public array $months = [];

    /**
     * @return array<int, array<int, array{month: \DateTimeInterface, state: CoverageState, description: string, level: int|null}>> year => month number => cell
     */
    public function getYears(): array
    {
        if ([] === $this->months) {
            return [];
        }

        $max = max(1, ...array_map(static fn (array $month): int => $month['count'] ?? 0, $this->months));
        $first = (int) $this->months[0]['month']->format('Y');
        $last = (int) $this->months[\count($this->months) - 1]['month']->format('Y');
        $years = array_fill_keys(range($first, $last), []);
        foreach ($this->months as $month) {
            $years[(int) $month['month']->format('Y')][(int) $month['month']->format('n')] = [
                'month' => $month['month'],
                'state' => $month['state'],
                'description' => $month['description'],
                'level' => $this->level($month['state'], $month['count'] ?? null, $max),
            ];
        }

        return $years;
    }

    private function level(CoverageState $state, ?int $count, int $max): ?int
    {
        return match (true) {
            CoverageState::Covered !== $state && CoverageState::Partial !== $state => null,
            null === $count => self::LEVEL_WITHOUT_COUNTS,
            default => max(1, (int) ceil(self::LEVELS * $count / $max)),
        };
    }
}
