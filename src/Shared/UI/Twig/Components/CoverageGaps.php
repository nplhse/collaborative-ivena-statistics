<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use App\Shared\Application\DataCoverage\CoverageGap;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The possible gaps of a period as a table, or the text that there is none.
 * See docs/03-development/twig-components.md#data-coverage.
 */
#[AsTwigComponent(name: 'CoverageGaps', template: '@Shared/components/CoverageGaps.html.twig')]
final class CoverageGaps
{
    /** Gaps shown before the rest is collapsed. */
    private const int VISIBLE = 10;

    /** @var list<CoverageGap> in chronological order */
    public array $gaps = [];

    /** Text without gaps. It names what was checked. */
    public string $emptyText = '';

    public function getDays(): int
    {
        return array_sum(array_map(static fn (CoverageGap $gap): int => $gap->days, $this->gaps));
    }

    /**
     * @return list<CoverageGap>
     */
    public function getVisible(): array
    {
        return \array_slice($this->gaps, 0, self::VISIBLE);
    }

    /**
     * @return list<CoverageGap>
     */
    public function getCollapsed(): array
    {
        return \array_slice($this->gaps, self::VISIBLE);
    }
}
