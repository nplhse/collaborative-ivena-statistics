<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Application;

use App\Allocation\Application\Contracts\HospitalDataSnapshotReaderInterface;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\ComparisonPrivacyRule;
use App\Statistics\DataQuality\AllocationVolumeDataQualityCalculator;
use App\Statistics\DataQuality\CoverageDataQualityCalculator;
use App\Statistics\DataQuality\DataFreshnessCalculator;
use App\Statistics\DataQuality\DataQualityExplanationBuilder;
use App\Statistics\DataQuality\DataQualityLevel;
use App\Statistics\DataQuality\DataQualityScoreCalculator;
use App\Statistics\DataQuality\Dto\DataQualityDimensionResult;
use App\Statistics\DataQuality\Dto\DataQualityHospitalSnapshot;
use App\Statistics\DataQuality\Dto\DataQualityReport;
use App\Statistics\DataQuality\Dto\TemporalCoverageResult;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalAllocationCountsQuery;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalLastDataDayQuery;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityParticipantHospitalIdsQuery;
use App\Statistics\DataQuality\RepresentativenessDataQualityCalculator;
use App\Statistics\DataQuality\SubgroupSupportDataQualityCalculator;
use App\Statistics\DataQuality\TemporalCoverageDataQualityCalculator;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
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
        #[Target('projection_cached')]
        private HospitalDataSnapshotReaderInterface $snapshots,
        private TemporalCoverageDataQualityCalculator $temporalCoverageCalculator,
        private ComparisonPrivacyGate $privacyGate,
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
        $rhythms = $this->hospitalRepository->findSubmissionRhythmsByIds(array_keys($lastDataDays));
        $ownHospitalIds = $this->viewer->ownHospitalIds($criteria->user);
        $freshness = $this->freshnessCalculator->calculate(
            $lastDataDays,
            $this->hospitalRepository->findNamesByIds(array_keys($lastDataDays)),
            $criteria->period,
            $this->clock->now(),
            $rhythms,
        )->visibleTo($ownHospitalIds);

        // The indication filter is ignored, like for the freshness: a rare indication does not lower the value.
        $temporalCoverage = $this->privacyGate->isWithheld($criteria->user, $criteria->scope, $criteria->period)
            ? null
            : $this->temporalCoverageCalculator->calculate(
                $this->snapshots->read(array_keys($lastDataDays)),
                $criteria->period,
                $this->clock->now(),
                $rhythms,
            );
        $scopeHospitalIds = [
            ...array_map(static fn (DataQualityHospitalSnapshot $hospital): int => $hospital->id, $population),
            ...array_keys($lastDataDays),
        ];
        $showsTemporalCoverageDays = null === $ownHospitalIds || [] === array_diff($scopeHospitalIds, $ownHospitalIds);

        $ratedLevel = $this->scoreCalculator->calculateOverall(
            $coverage,
            $representativeness,
            $subgroupSupport,
            $allocationVolume,
        );

        $overallLevel = $this->scoreCalculator->limitByTemporalCoverage($ratedLevel, $temporalCoverage?->level);

        [$explanationKey, $explanationParameters] = $this->explanationBuilder->build(
            $ratedLevel,
            $coverage,
            $representativeness,
            $subgroupSupport,
            $allocationVolume,
        );

        if ($overallLevel !== $ratedLevel) {
            $explanationKey = 'stats.data_quality.explanation.temporal_coverage';
            $explanationParameters = [];
        }

        // In a small scope the median and the hospitals per volume band are single hospitals' counts (#1860, #2009).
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
            [
                ...$this->buildDimensionSummaries($coverage, $representativeness, $subgroupSupport, $allocationVolume, $showsHospitalVolumes),
                ...($temporalCoverage instanceof TemporalCoverageResult ? [$this->temporalCoverageSummary($temporalCoverage, \count($lastDataDays), $showsTemporalCoverageDays)] : []),
            ],
            $freshness,
            $showsHospitalVolumes,
            $showsAllocationTotals,
            $temporalCoverage instanceof TemporalCoverageResult,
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

    /**
     * The percentage and the days only for administrators and viewers who may see every hospital of the scope (ADR 058).
     */
    private function temporalCoverageSummary(TemporalCoverageResult $result, int $hospitals, bool $showsDays): DataQualityDimensionResult
    {
        $key = 'stats.data_quality.dimension.temporal_coverage';
        if (!$result->level instanceof DataQualityLevel) {
            return new DataQualityDimensionResult(
                'temporal_coverage',
                null,
                $this->translator->trans('stats.data_state.not_applicable.short', [], 'statistics'),
                $key.'.hint_not_due',
            );
        }

        if (!$showsDays) {
            return new DataQualityDimensionResult(
                'temporal_coverage',
                $result->level,
                '—',
                DataQualityLevel::High === $result->level ? $key.'.hint_ok' : $key.'.hint_gaps',
            );
        }

        return new DataQualityDimensionResult(
            'temporal_coverage',
            $result->level,
            $this->share((float) ($result->coveredDays / $result->dueDays) * 100.0),
            $key.'.hint_days',
            ['covered' => $result->coveredDays, 'due' => $result->dueDays, 'hospitals' => $hospitals],
        );
    }

    private function share(float $percent): string
    {
        return $this->shareFormatter->format($percent, $this->translator->getLocale(), short: true, dropZeroFraction: true);
    }
}
