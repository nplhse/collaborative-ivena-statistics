<?php

declare(strict_types=1);

namespace App\Statistics\Application\TopList;

use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticWidget;
use App\Statistics\Application\DTO\StatisticWidgetType;
use App\Statistics\Application\DTO\WidgetPayload\TableWidgetPayload;
use App\Statistics\Application\DTO\WidgetPayload\WidgetPayloadNormalizer;
use App\Statistics\Application\TopDiagnosesQuery;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class TopDiagnosesReport implements TopListDefinitionInterface
{
    public function __construct(
        private TopDiagnosesQuery $topDiagnosesQuery,
        private TopListLimitPolicy $reportLimitPolicy,
        private WidgetPayloadNormalizer $widgetPayloadNormalizer,
        private TranslatorInterface $translator,
        private TopListCatalogCrossReference $catalogCrossReference,
        private CellSuppressionLabel $cellSuppressionLabel,
        private ShareFormatter $shareFormatter,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'top_diagnoses';
    }

    #[\Override]
    public function labelTranslationKey(): string
    {
        return 'stats.top_lists.top_diagnoses.label';
    }

    #[\Override]
    public function descriptionTranslationKey(): string
    {
        return 'stats.top_lists.top_diagnoses.description';
    }

    #[\Override]
    public function icon(): string
    {
        return 'tabler:id';
    }

    #[\Override]
    public function catalogDimension(): CatalogDimensionKey
    {
        return CatalogDimensionKey::Indication;
    }

    #[\Override]
    public function tableLabelColumnTranslationKey(): string
    {
        return 'stats.top_lists.table.diagnosis';
    }

    #[\Override]
    public function supports(StatisticsFilter $filter): bool
    {
        return true;
    }

    #[\Override]
    public function requiredProjectionColumn(): ?string
    {
        return null;
    }

    #[\Override]
    public function fetchRanking(StatisticsContext $context, int $limit): TopListRanking
    {
        $data = $this->topDiagnosesQuery->fetch($context, $limit + 1); // one more row, see fromAggregates()

        return TopListRanking::fromAggregates(
            $data['rows'],
            $data['totalAllocations'],
            $limit,
            $this->translator->trans(TopListRanking::UNKNOWN_TRANSLATION_KEY, [], 'statistics'),
        );
    }

    #[\Override]
    public function toTableWidget(TopListRanking $ranking): StatisticWidget
    {
        $rows = [];
        $labelRowTargets = [];
        $insightRowTargets = [];
        $shareBars = [];

        foreach ($ranking->rows as $row) {
            $hiddenLabel = null !== $row->suppression ? $this->cellSuppressionLabel->label($row->suppression) : null;
            $rows[] = [
                (string) $row->rank,
                $row->label,
                $hiddenLabel ?? LocaleNumberFormat::count($row->count, $this->translator->getLocale()),
                $hiddenLabel ?? $this->shareFormatter->format($row->share, $this->translator->getLocale(), short: true),
            ];
            $labelRowTargets[] = $this->catalogCrossReference->labelRowTarget(
                $this->key(),
                $row->publicId,
            );
            $insightRowTargets[] = $this->catalogCrossReference->insightRowTarget(
                $this->key(),
                $row->entityId,
            );
            $shareBars[] = null !== $hiddenLabel ? null : $row->share;
        }

        $payload = new TableWidgetPayload(
            [
                'stats.top_lists.table.rank',
                'stats.top_lists.table.diagnosis',
                'stats.top_lists.table.count',
                'stats.top_lists.table.share',
            ],
            $rows,
            [
                'numericColumnStartIndex' => 3,
                'labelRowTargets' => $labelRowTargets,
                'insightRowTargets' => $insightRowTargets,
                'shareBars' => $shareBars,
                'hasSuppressedCells' => $ranking->hasSuppressedRows(),
            ],
        );

        return new StatisticWidget(
            StatisticWidgetType::Table,
            $this->key().'_table',
            $this->widgetPayloadNormalizer->normalize($payload),
        );
    }

    #[\Override]
    public function build(StatisticsContext $context, int $limit): StatisticWidget
    {
        return $this->toTableWidget($this->fetchRanking($context, $limit));
    }

    #[\Override]
    public function allowedLimits(): array
    {
        return $this->reportLimitPolicy->allowed();
    }
}
