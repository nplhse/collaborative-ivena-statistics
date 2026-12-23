<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Domain\DTO;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A duration in minutes of a plugin fact source (ADR 059), for box plots. NULL and negative values count as missing.
 */
final readonly class AnalysisMeasure
{
    /**
     * @param string $column the qualified column, `<fact source alias>.<column>`
     */
    public function __construct(
        public string $key,
        public FactSourceJoin $factSource,
        public string $column,
        public TranslatableInterface $label,
    ) {
    }

    public function validCondition(): string
    {
        return \sprintf('%s IS NOT NULL AND %s >= 0', $this->column, $this->column);
    }
}
