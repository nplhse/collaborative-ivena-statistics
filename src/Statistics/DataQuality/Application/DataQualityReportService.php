<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Application;

use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyRule;
use App\Statistics\DataQuality\AllocationVolumeDataQualityCalculator;
use App\Statistics\DataQuality\CoverageDataQualityCalculator;
use App\Statistics\DataQuality\DataFreshnessCalculator;
use App\Statistics\DataQuality\DataQualityExplanationBuilder;
use App\Statistics\DataQuality\DataQualityLevel;
use App\Statistics\DataQuality\DataQualityScoreCalculator;
use App\Statistics\DataQuality\Dto\DataQualityDimensionResult;
use App\Statistics\DataQuality\Dto\DataQualityReport;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalAllocationCountsQuery;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalLastDataDayQuery;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityParticipantHospitalIdsQuery;
use App\Statistics\DataQuality\RepresentativenessDataQualityCalculator;
use App\Statistics\DataQuality\SubgroupSupportDataQualityCalculator;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class DataQualityReportService
{
    public function __construct(
        private DataQualityPopulationResolver $populationResolver,
        private DataQualityParticipantHospitalIdsQuery $participantQuery,
        private DataQualityHospitalAllocationCountsQuery $allocationCountsQuery,
        private HospitalRepository $hospitalRepository,
        private CoverageDataQualityCalculator $coverageCalculator,
        private RepresentativenessDataQualityCalculator $representativenessCalculator,
        private SubgroupSupportDataQualityCalculator $subgroupSupportCalculator,
        private AllocationVolumeDataQualityCalculator $allocationVolumeCalculator,
        private DataQualityScoreCalculator $scoreCalculator,
        private DataQualityExplanationBuilder $explanationBuilder,
        private DataQualityHospitalLastDataDayQuery $lastDataDayQuery,
        private DataFreshnessCalculator $freshnessCalculator,
        private ClockInterface $clock,
        private CellSuppressionViewer $viewer,
        private ShareFormatter $shareFormatter,
        private TranslatorInterface $translator,
    ) {
    }

    public function build(DataQualityCriteria $criteria): DataQualityReport
    {
        $population = $this->populationResolver->resolve($criteria->filter, $criteria->user);
        $participantIds = $this->participantQuery->fetch(
            $criteria->indicationId,
            $criteria->period,
            $criteria->scope,
        );

        $coverage = $this->coverageCalculator->calculate(\count($population), \count($participantIds));
        $representativeness = $this->representativenessCalculator->calculate($population, $participantIds);
        $subgroupSupport = $this->subgroupSupportCalculator->calculate($population, $participantIds);

        $allocationCounts = $this->allocationCountsQuery->fetch(
            $criteria->indicationId,
            $criteria->period,
            $criteria->scope,
        );
        $hospitalNames = $this->hospitalRepository->findNamesByIds(array_keys($allocationCounts));
        $allocationVolume = $this->allocationVolumeCalculator->calculate($allocationCounts, $hospitalNames);

        $lastDataDays = $this->lastDataDayQuery->fetch($criteria->period, $criteria->scope);
        $freshness = $this->freshnessCalculator->calculate(
            $lastDataDays,
            $this->hospitalRepository->findNamesByIds(array_keys($lastDataDays)),
            $criteria->period,
            $this->clock->now(),
            $this->hospitalRepository->findSubmissionRhythmsByIds(array_keys($lastDataDays)),
        )->visibleTo($this->viewer->ownHospitalIds($criteria->user));

        $overallLevel = $this->scoreCalculator->calculateOverall(
            $coverage,
            $representativeness,
            $subgroupSupport,
            $allocationVolume,
        );

        [$explanationKey, $explanationParameters] = $this->explanationBuilder->build(
            $overallLevel,
            $coverage,
            $representativeness,
            $subgroupSupport,
            $allocationVolume,
        );

        // In a small scope the median and the hospitals per volume band are single hospitals' counts (#1860, #2009).
        $ownHospitalIds = $this->viewer->ownHospitalIds($criteria->user);
        $showsHospitalVolumes = null === $ownHospitalIds;
        // The total and the mean are the page's figures, so they follow the comparison rule like the page (#1857, #2795).
        $showsAllocationTotals = null === $ownHospitalIds || ComparisonPrivacyRule::isShown($allocationCounts, $ownHospitalIds);
        if (!$showsHospitalVolumes && 'stats.data_quality.explanation.low_allocation_volume' === $explanationKey) {
            $explanationKey = 'stats.data_quality.explanation.low_allocation_volume_without_share';
            $explanationParameters = [];
        }

        return new DataQualityReport(
            $overallLevel,
            $explanationKey,
            $explanationParameters,
            $criteria->scopeLabel,
            $criteria->periodLabel,
            $coverage,
            $representativeness,
            $subgroupSupport,
            $allocationVolume,
            $this->buildDimensionSummaries($coverage, $representativeness, $subgroupSupport, $allocationVolume, $showsHospitalVolumes),
            $freshness,
            $showsHospitalVolumes,
            $showsAllocationTotals,
        );
    }

    /**
     * @return list<DataQualityDimensionResult>
     */
    private function buildDimensionSummaries(
        \App\Statistics\DataQuality\Dto\CoverageResult $coverage,
        \App\Statistics\DataQuality\Dto\RepresentativenessResult $representativeness,
        \App\Statistics\DataQuality\Dto\SubgroupSupportResult $subgroupSupport,
        \App\Statistics\DataQuality\Dto\AllocationVolumeResult $allocationVolume,
        bool $showsHospitalVolumes,
    ): array {
        return [
            new DataQualityDimensionResult(
                'coverage',
                $coverage->level,
                $this->share($coverage->coveragePercentage),
                'stats.data_quality.dimension.coverage.hint',
                [
                    'participating' => $coverage->participatingHospitals,
                    'total' => $coverage->totalHospitals,
                ],
            ),
            new DataQualityDimensionResult(
                'representativeness',
                $representativeness->level,
                LocaleNumberFormat::decimal($representativeness->averageDifference, 2, $this->translator->getLocale()),
                DataQualityLevel::High === $representativeness->level
                    ? 'stats.data_quality.dimension.representativeness.hint_similar'
                    : 'stats.data_quality.dimension.representativeness.hint_divergent',
            ),
            new DataQualityDimensionResult(
                'subgroup',
                $subgroupSupport->level,
                $this->share($subgroupSupport->ratedShare * 100.0),
                \count($subgroupSupport->weaklySupportedCells) > 0
                    ? 'stats.data_quality.dimension.subgroup.hint_weak'
                    : 'stats.data_quality.dimension.subgroup.hint_ok',
                ['weakCount' => \count($subgroupSupport->weaklySupportedCells)],
            ),
            new DataQualityDimensionResult(
                'allocation',
                $allocationVolume->level,
                $showsHospitalVolumes ? $this->share($allocationVolume->shareHospitalsWithSufficientAllocations * 100.0) : '—',
                DataQualityLevel::High === $allocationVolume->level
                    ? 'stats.data_quality.dimension.allocation.hint_ok'
                    : 'stats.data_quality.dimension.allocation.hint_low',
            ),
        ];
    }

    private function share(float $percent): string
    {
        return $this->shareFormatter->format($percent, $this->translator->getLocale(), short: true, dropZeroFraction: true);
    }
}
