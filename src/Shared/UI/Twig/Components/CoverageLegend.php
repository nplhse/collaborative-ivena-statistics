<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use App\Shared\Application\DataCoverage\CoverageState;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The legend of a display of the data coverage. See docs/03-development/twig-components.md#data-coverage.
 */
#[AsTwigComponent(name: 'CoverageLegend', template: '@Shared/components/CoverageLegend.html.twig')]
final class CoverageLegend
{
    /** What the shades count, for example "Allocations". Without it, the legend has no scale. */
    public ?string $quantity = null;

    /** Name of the state "no records" on this page, for example "No allocations". */
    public ?string $noRecordsLabel = null;

    /**
     * The states the display can show, as values of {@see CoverageState}.
     *
     * @var list<string>
     */
    public array $states = [];

    /**
     * @return list<CoverageState>
     */
    public function getStateItems(): array
    {
        return array_map(CoverageState::from(...), $this->states);
    }
}
