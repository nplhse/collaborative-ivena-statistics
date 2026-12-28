<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Registry;

use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisMeasure;
use App\Statistics\GenericAnalysis\Domain\DTO\FactSourceJoin;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDimensionType;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Turns the encounter fact sources of the plugins into analysis dimensions (ADR 059). A dimension value is valid when
 * the fact source has a row for the allocation's encounter and the row holds one of the dimension's bucket keys;
 * otherwise the value is NULL (missing or unavailable), and analyses leave such rows out.
 *
 * Each plugin with a record fact source also gets its linkage dimension `<plugin key>.linkage`: an allocation is
 * "linked" when its assigned encounter of the same hospital has a row in the record fact source, and "not linked"
 * otherwise, so every allocation of the population counts (ADR 059, "Missing data and analysed population").
 */
final class PluginDimensions
{
    public const string LINKAGE = 'linkage';

    public const string LINKED = 'linked';

    public const string NOT_LINKED = 'not_linked';

    private const string DOMAIN = 'statistics';

    /**
     * @param list<EncounterFactSource> $factSources
     *
     * @return list<AnalysisDimension>
     */
    public static function from(array $factSources): array
    {
        $dimensions = [];
        foreach (self::joins($factSources) as [$source, $join]) {
            foreach ($source->dimensions as $dimension) {
                $column = $join->alias.'.'.$dimension->column;
                $labels = [];
                foreach ($dimension->buckets as $bucket) {
                    $labels[$bucket->key] = $bucket->label;
                }

                // Bucket keys are validated as [a-z0-9_] when the container is built, so they are safe as literals.
                $dimensions[] = new AnalysisDimension(
                    key: $dimension->key,
                    column: $column,
                    type: AnalysisDimensionType::Categorical,
                    sqlExpression: \sprintf("CASE WHEN %s IN ('%s') THEN %s END", $column, implode("', '", array_keys($labels)), $column),
                    factSource: $join,
                    label: $dimension->label,
                    valueLabelTranslatables: $labels,
                    glossaryRoute: $dimension->glossaryRoute,
                    glossarySection: $dimension->glossarySection,
                );
            }

            if ($source->pluginRecord) {
                $dimensions[] = new AnalysisDimension(
                    key: $source->pluginKey.'.'.self::LINKAGE,
                    column: $join->alias.'.encounter_id',
                    type: AnalysisDimensionType::Categorical,
                    sqlExpression: \sprintf("CASE WHEN %s.encounter_id IS NULL THEN '%s' ELSE '%s' END", $join->alias, self::NOT_LINKED, self::LINKED),
                    factSource: $join,
                    label: new TranslatableMessage('stats.analysis_explorer.plugin_linkage.dimension', ['record' => $source->label], self::DOMAIN),
                    valueLabelTranslatables: [
                        self::LINKED => new TranslatableMessage('stats.analysis_explorer.plugin_linkage.linked', domain: self::DOMAIN),
                        self::NOT_LINKED => new TranslatableMessage('stats.analysis_explorer.plugin_linkage.not_linked', domain: self::DOMAIN),
                    ],
                );
            }
        }

        return $dimensions;
    }

    /**
     * The measures of the fact sources, joined under the same aliases as their dimensions.
     *
     * @param list<EncounterFactSource> $factSources
     *
     * @return list<AnalysisMeasure>
     */
    public static function measures(array $factSources): array
    {
        $measures = [];
        foreach (self::joins($factSources) as [$source, $join]) {
            foreach ($source->measures as $measure) {
                $measures[] = new AnalysisMeasure($measure->key, $join, $join->alias.'.'.$measure->column, $measure->label);
            }
        }

        return $measures;
    }

    /**
     * One join per fact source, aliased fs1, fs2, … in the order of the fact source keys.
     *
     * @param list<EncounterFactSource> $factSources
     *
     * @return list<array{EncounterFactSource, FactSourceJoin}>
     */
    private static function joins(array $factSources): array
    {
        usort($factSources, static fn (EncounterFactSource $a, EncounterFactSource $b): int => $a->key <=> $b->key);

        $joins = [];
        foreach ($factSources as $index => $source) {
            $joins[] = [$source, new FactSourceJoin($source->pluginKey, $source->table, 'fs'.($index + 1))];
        }

        return $joins;
    }
}
