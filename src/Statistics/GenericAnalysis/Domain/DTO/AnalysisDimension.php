<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Domain\DTO;

use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDataSource;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDimensionType;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Whitelisted dimension metadata (column/expression comes only from the registry). Column and expression are
 * qualified with their table alias ({@see \App\Statistics\GenericAnalysis\Domain\AllocationProjection::ALIAS} for
 * allocation dimensions).
 */
final readonly class AnalysisDimension
{
    public const string ALLOCATION_TOTAL_KEY = 'allocation_total';

    /**
     * @param array<int|string, string>            $valueLabels
     * @param array<int|string, string>            $valueLabelTranslationKeys
     * @param list<string>                         $nullBucketKeys            Bucket keys representing missing source data (e.g. age_group "unknown")
     * @param array<string, TranslatableInterface> $valueLabelTranslatables   bucket labels of a plugin dimension, in display order
     * @param list<string>                         $bucketOrder               bucket keys in display order, when their text does not sort by meaning (hospital size)
     */
    public function __construct(
        public string $key,
        public string $column,
        public AnalysisDimensionType $type,
        public string $recommendedChartType = 'bar',
        public ?string $sqlExpression = null,
        /** @var array<int|string, string> */
        public array $valueLabels = [],
        /** @var array<int|string, string> */
        public array $valueLabelTranslationKeys = [],
        public array $nullBucketKeys = [],
        public ?string $requiresNonNullSourceColumn = null,
        public AnalysisDataSource $dataSource = AnalysisDataSource::Allocations,
        public ?FactSourceJoin $factSource = null,
        public ?TranslatableInterface $label = null,
        public array $valueLabelTranslatables = [],
        public ?string $glossaryRoute = null,
        public ?string $glossarySection = null,
        public array $bucketOrder = [],
    ) {
    }

    /**
     * Position of each bucket for a dimension with a fixed display order: the order the plugin gives its buckets
     * (ADR 059) or the bucket order of a core dimension. Empty when the buckets sort by key.
     *
     * @return array<int|string, int>
     */
    public function bucketPositions(): array
    {
        return array_flip([] !== $this->bucketOrder ? $this->bucketOrder : array_map(strval(...), array_keys($this->valueLabelTranslatables)));
    }

    /**
     * The same order for an axis as rows and as columns: the fixed display order, or by key.
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    public function sortBucketKeys(array $keys): array
    {
        $order = $this->bucketPositions();
        usort($keys, static fn (string $a, string $b): int => [$order[$a] ?? \PHP_INT_MAX, $a] <=> [$order[$b] ?? \PHP_INT_MAX, $b]);

        return $keys;
    }

    public function selectExpression(): string
    {
        return $this->sqlExpression ?? $this->column;
    }
}
