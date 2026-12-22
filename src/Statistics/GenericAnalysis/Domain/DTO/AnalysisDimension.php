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
    ) {
    }

    public function selectExpression(): string
    {
        return $this->sqlExpression ?? $this->column;
    }
}
