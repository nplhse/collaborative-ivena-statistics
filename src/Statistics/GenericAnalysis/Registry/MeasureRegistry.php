<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Registry;

use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisMeasure;

/**
 * The measures of the plugin fact sources (ADR 059). They share the join aliases of {@see PluginDimensions}.
 */
final class MeasureRegistry
{
    /** @var array<string, AnalysisMeasure> */
    private array $measures = [];

    public function __construct(?EncounterFactSourceRegistry $factSources = null)
    {
        foreach (PluginDimensions::measures($factSources?->all() ?? []) as $measure) {
            $this->measures[$measure->key] = $measure;
        }
    }

    public function has(string $key): bool
    {
        return isset($this->measures[$key]);
    }

    public function get(string $key): AnalysisMeasure
    {
        return $this->measures[$key] ?? throw new \InvalidArgumentException(\sprintf('Unknown analysis measure "%s".', $key));
    }

    /**
     * @return list<AnalysisMeasure>
     */
    public function all(): array
    {
        return array_values($this->measures);
    }
}
