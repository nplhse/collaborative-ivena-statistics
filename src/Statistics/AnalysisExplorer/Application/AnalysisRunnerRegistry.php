<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\Exception\UnsupportedAnalysisException;
use App\Statistics\GenericAnalysis\Registry\DimensionRegistry;

final readonly class AnalysisRunnerRegistry
{
    public function __construct(
        private AllocationsAnalysisRunner $allocationsAnalysisRunner,
        private HospitalsAnalysisRunner $hospitalsAnalysisRunner,
        private DimensionRegistry $dimensionRegistry,
    ) {
    }

    /**
     * An unsupported analysis fails here; the returned closure computes the result, once the privacy rules allow it
     * ({@see Comparison\ExplorerPrivacyGuard}).
     *
     * @return \Closure(): AnalysisRunResult
     *
     * @throws UnsupportedAnalysisException
     */
    public function prepare(AnalysisViewConfig $config, AnalysisQuery $query): \Closure
    {
        foreach ($this->runners() as $runner) {
            if ($runner->supports($config)) {
                return fn (): AnalysisRunResult => $this->run($runner, $config, $query);
            }
        }

        throw UnsupportedAnalysisException::forDataSource($config->dataSourceKey);
    }

    private function run(Contract\AnalysisRunnerInterface $runner, AnalysisViewConfig $config, AnalysisQuery $query): AnalysisRunResult
    {
        $result = $runner->run($query);

        return new AnalysisRunResult(
            title: $config->title,
            metricKeys: $result->metricKeys,
            visualMetricKey: $result->visualMetricKey,
            rowAxis: $result->rowAxis,
            columnAxis: $result->columnAxis,
            rows: $result->rows,
            totals: $result->totals,
            measureKey: $result->measureKey,
            columnKeys: $this->columnKeys($result),
        );
    }

    /**
     * The groups of a comparison have no column axis; their rows already come in the order of the groups.
     *
     * @return list<string>
     */
    private function columnKeys(AnalysisRunResult $result): array
    {
        if (!$result->columnAxis instanceof AnalysisAxisRef) {
            return [];
        }

        $keys = [];
        foreach ($result->rows as $row) {
            if (null !== $row->seriesKey) {
                $keys[$row->seriesKey] = $row->seriesKey;
            }
        }

        return $this->dimensionRegistry->get($result->columnAxis->toRegistryKey())->sortBucketKeys(array_values($keys));
    }

    /**
     * @return list<Contract\AnalysisRunnerInterface>
     */
    private function runners(): array
    {
        return [$this->allocationsAnalysisRunner, $this->hospitalsAnalysisRunner];
    }
}
