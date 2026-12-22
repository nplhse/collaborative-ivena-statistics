<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\DTO;

/**
 * How many allocations of the scope with its filters an analysis evaluates (ADR 059, section 5).
 */
final readonly class ExplorerDataBasis
{
    public function __construct(
        public int $included,
        public int $total,
    ) {
    }

    /**
     * The share in percent with one decimal. Rounding never turns a positive share into 0 or an incomplete one into
     * 100; {@see self::shareBound()} says when the value is a bound.
     */
    public function sharePercent(): float
    {
        return match ($this->shareBound()) {
            'below' => 0.1,
            'above' => 99.9,
            default => round($this->share(), 1),
        };
    }

    /**
     * @return 'above'|'below'|'exact'
     */
    public function shareBound(): string
    {
        $rounded = round($this->share(), 1);

        return match (true) {
            $this->included > 0 && $rounded < 0.1 => 'below',
            $this->included < $this->total && $rounded > 99.9 => 'above',
            default => 'exact',
        };
    }

    private function share(): float
    {
        return $this->included * 100 / $this->total;
    }
}
