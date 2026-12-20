<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Domain\DTO;

use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;

final readonly class AnalysisAxisRef
{
    /**
     * @param string $dimensionKey a key of the data source capabilities; core keys are listed in {@see AnalysisDimensionKey}
     */
    public function __construct(
        public string $dimensionKey,
        public ?AnalysisDimensionGrain $grain = null,
    ) {
    }

    public function isTemporalPrimary(): bool
    {
        return AnalysisDimensionKey::Time->value === $this->dimensionKey;
    }

    public function resolvedGrain(): AnalysisDimensionGrain
    {
        if ($this->isTemporalPrimary()) {
            return $this->grain ?? AnalysisDimensionGrain::Month;
        }

        return $this->grain ?? AnalysisDimensionGrain::Total;
    }

    public function toRegistryKey(): string
    {
        if ($this->isTemporalPrimary()) {
            $grain = $this->resolvedGrain();
            if (AnalysisDimensionGrain::Total === $grain) {
                return AnalysisDimension::ALLOCATION_TOTAL_KEY;
            }

            return $grain->registryTemporalKey();
        }

        return $this->dimensionKey;
    }

    public function isTemporal(): bool
    {
        return $this->isTemporalPrimary()
            || $this->resolvedGrain()->isTemporal();
    }

    public function isBreakdown(): bool
    {
        return !$this->isTemporalPrimary();
    }

    /**
     * @return array{dimension: string, grain: ?string}
     */
    public function toStateArray(): array
    {
        $grain = $this->resolvedGrain();

        return [
            'dimension' => $this->dimensionKey,
            'grain' => $this->isTemporalPrimary() || $grain->isTemporal()
                ? $grain->value
                : (AnalysisDimensionGrain::Total === $grain ? 'total' : $grain->value),
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function fromStateArray(array $state): self
    {
        $dimensionValue = $state['dimension'] ?? null;
        if (!\is_string($dimensionValue) || '' === $dimensionValue) {
            throw new InvalidExplorerConfigException('stats.analysis_explorer.validation.unsupported_dimension');
        }

        if (!AnalysisDimensionKey::tryFrom($dimensionValue) instanceof AnalysisDimensionKey) {
            throw new InvalidExplorerConfigException('stats.analysis_explorer.validation.unsupported_dimension', ['rows' => $dimensionValue]);
        }

        $grainValue = $state['grain'] ?? null;
        $grain = null;
        if (\is_string($grainValue) && '' !== $grainValue) {
            $grain = AnalysisDimensionGrain::tryFrom($grainValue);
            if (!$grain instanceof AnalysisDimensionGrain) {
                throw new InvalidExplorerConfigException('stats.analysis_explorer.validation.unsupported_dimension', ['grain' => $grainValue]);
            }
        }

        return new self(
            dimensionKey: $dimensionValue,
            grain: $grain,
        );
    }

    public static function time(AnalysisDimensionGrain $grain): self
    {
        return new self(AnalysisDimensionKey::Time->value, $grain);
    }

    public static function breakdown(string $dimensionKey): self
    {
        return new self($dimensionKey, AnalysisDimensionGrain::Total);
    }
}
