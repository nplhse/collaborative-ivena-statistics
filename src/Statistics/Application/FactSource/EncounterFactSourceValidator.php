<?php

declare(strict_types=1);

namespace App\Statistics\Application\FactSource;

use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\StatisticsPolicy;

/**
 * Checks the encounter fact sources of the plugins (ADR 059, "Lifecycle, performance and validation"). Every statistics
 * key starts with the plugin key and a dot; core keys contain no dot, so a plugin key can never replace a core key.
 * Table and column names must be plain identifiers, because the core puts them into SQL.
 */
final class EncounterFactSourceValidator
{
    public const string NAME = '[a-z][a-z0-9_]{0,62}';

    public const string IDENTIFIER = '/^[a-z_][a-z0-9_]{0,62}$/';

    public const string BUCKET_KEY = '/^[a-z0-9][a-z0-9_]{0,62}$/';

    /** Bucket keys the core uses for rows without a valid value (ADR 059, "Missing data and analysed population"). */
    public const array RESERVED_BUCKET_KEYS = ['missing', 'unavailable'];

    /**
     * @param array<string, list<EncounterFactSource>> $factSources by provider class
     * @param list<string>                             $pluginKeys  the keys of the registered plugin bundles
     *
     * @return list<string> one message per problem
     */
    public static function problems(array $factSources, array $pluginKeys): array
    {
        $problems = [];
        $keys = [];
        $records = [];
        foreach ($factSources as $provider => $sources) {
            foreach ($sources as $source) {
                $name = \sprintf('Encounter fact source "%s" of plugin "%s" (%s)', $source->key, $source->pluginKey, $provider);

                if (!\in_array($source->pluginKey, $pluginKeys, true)) {
                    $problems[] = \sprintf('%s: no registered plugin bundle has the key "%s".', $name, $source->pluginKey);
                }
                if (StatisticsPolicy::OwnHospitals !== $source->policy) {
                    $problems[] = \sprintf('%s: encounter fact sources support only the policy "%s".', $name, StatisticsPolicy::OwnHospitals->value);
                }
                if (1 !== preg_match(self::IDENTIFIER, $source->table)) {
                    $problems[] = \sprintf('%s: the table "%s" is not a plain identifier.', $name, $source->table);
                }
                if ($source->pluginRecord) {
                    $records[$source->pluginKey][] = $source->key;
                }

                $problems = [...$problems, ...self::keyProblems($name, 'fact source', $source->key, $source->pluginKey, $keys)];
                foreach ($source->dimensions as $dimension) {
                    $problems = [...$problems, ...self::keyProblems($name, 'dimension', $dimension->key, $source->pluginKey, $keys)];
                    $problems = [...$problems, ...self::columnProblems($name, $dimension->key, $dimension->column)];
                    if ([] === $dimension->buckets) {
                        $problems[] = \sprintf('%s: the dimension "%s" has no buckets.', $name, $dimension->key);
                    }

                    $bucketKeys = [];
                    foreach ($dimension->buckets as $bucket) {
                        if (1 !== preg_match(self::BUCKET_KEY, $bucket->key) || \in_array($bucket->key, self::RESERVED_BUCKET_KEYS, true)) {
                            $problems[] = \sprintf('%s: the bucket key "%s" of the dimension "%s" is invalid or reserved.', $name, $bucket->key, $dimension->key);
                        }
                        if (isset($bucketKeys[$bucket->key])) {
                            $problems[] = \sprintf('%s: the dimension "%s" lists the bucket "%s" twice.', $name, $dimension->key, $bucket->key);
                        }
                        $bucketKeys[$bucket->key] = true;
                    }
                }
                foreach ($source->measures as $measure) {
                    $problems = [...$problems, ...self::keyProblems($name, 'measure', $measure->key, $source->pluginKey, $keys)];
                    $problems = [...$problems, ...self::columnProblems($name, $measure->key, $measure->column)];
                }
            }
        }

        foreach ($records as $pluginKey => $sourceKeys) {
            if (\count($sourceKeys) > 1) {
                $problems[] = \sprintf('Plugin "%s" marks more than one encounter fact source as its record: %s.', $pluginKey, implode(', ', $sourceKeys));
            }
        }

        return $problems;
    }

    /**
     * @param array<string, string> $keys statistics keys seen so far, with the definition that declared them
     *
     * @return list<string>
     */
    private static function keyProblems(string $name, string $kind, string $key, string $pluginKey, array &$keys): array
    {
        $problems = [];
        if (1 !== preg_match('/^'.preg_quote($pluginKey, '/').'\.'.self::NAME.'$/', $key)) {
            $problems[] = \sprintf('%s: the %s key "%s" must be "%s.<name>" with a lowercase name.', $name, $kind, $key, $pluginKey);
        }
        if ($key === $pluginKey.'.linkage') {
            $problems[] = \sprintf('%s: the %s key "%s" is reserved for the linkage dimension the core derives from the plugin record.', $name, $kind, $key);
        }
        if (isset($keys[$key])) {
            $problems[] = \sprintf('%s: the %s key "%s" is already declared by %s.', $name, $kind, $key, $keys[$key]);
        }
        $keys[$key] = $name;

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function columnProblems(string $name, string $key, string $column): array
    {
        if (1 === preg_match(self::IDENTIFIER, $column) && 'encounter_id' !== $column) {
            return [];
        }

        return [\sprintf('%s: the column "%s" of "%s" is not a plain identifier or is the join column.', $name, $column, $key)];
    }
}
