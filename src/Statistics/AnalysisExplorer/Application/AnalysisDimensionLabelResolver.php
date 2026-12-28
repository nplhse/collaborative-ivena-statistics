<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Cohort\HospitalCohortLabelResolver;
use App\Statistics\GenericAnalysis\Application\Contract\GenericAnalysisEntityLabelResolverInterface;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisDimension;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResult;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDimensionType;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AnalysisDimensionLabelResolver
{
    /** @var array<string, array<int, string>> */
    private array $entityLabelsByDimension = [];

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly GenericAnalysisEntityLabelResolverInterface $entityLabelResolver,
        private readonly HospitalCohortLabelResolver $hospitalCohortLabelResolver,
    ) {
    }

    public function warmEntityLabels(
        AnalysisResult $result,
        AnalysisDimension $primary,
        ?AnalysisDimension $series,
    ): void {
        /** @var array<string, list<int>> $idsByDimension */
        $idsByDimension = [];

        foreach ($result->rows as $row) {
            $this->collectEntityId($idsByDimension, $primary->key, $row->bucket);
            if ($series instanceof AnalysisDimension) {
                $this->collectEntityId($idsByDimension, $series->key, $row->series);
            }
        }

        $labels = [];
        foreach ($idsByDimension as $dimensionKey => $ids) {
            $labels[$dimensionKey] = $this->entityLabelResolver->resolve($dimensionKey, $ids);
        }

        $this->entityLabelsByDimension = $labels;
    }

    /**
     * @param list<array{bucket: mixed, series?: mixed, value: mixed}> $rawRows
     */
    public function warmDistributionEntityLabels(
        array $rawRows,
        AnalysisDimension $primary,
        ?AnalysisDimension $series,
    ): void {
        /** @var array<string, list<int>> $idsByDimension */
        $idsByDimension = [];

        foreach ($rawRows as $rawRow) {
            $this->collectEntityId($idsByDimension, $primary->key, $rawRow['bucket'] ?? null);
            if ($series instanceof AnalysisDimension) {
                $this->collectEntityId($idsByDimension, $series->key, $rawRow['series'] ?? null);
            }
        }

        $labels = [];
        foreach ($idsByDimension as $dimensionKey => $ids) {
            $labels[$dimensionKey] = $this->entityLabelResolver->resolve($dimensionKey, $ids);
        }

        $this->entityLabelsByDimension = $labels;
    }

    public function labelFor(AnalysisDimension $dimension, int|string|float|null $bucket): string
    {
        if (null === $bucket || '' === $bucket) {
            return '';
        }

        $bucketKey = $this->bucketKey($bucket);

        if ('__null__' === $bucketKey) {
            return $this->translator->trans('stats.analysis_explorer.bucket.unknown', [], 'statistics');
        }

        if (isset($dimension->valueLabelTranslatables[$bucketKey])) {
            return $dimension->valueLabelTranslatables[$bucketKey]->trans($this->translator);
        }

        if ('hospital_cohort' === $dimension->key || 'hospital_master_cohort' === $dimension->key) {
            $cohortKey = HospitalCohortKey::tryFrom($bucketKey);
            if ($cohortKey instanceof HospitalCohortKey) {
                return $this->hospitalCohortLabelResolver->label($cohortKey);
            }
        }

        $lookupKey = is_numeric($bucketKey) ? (int) $bucketKey : $bucketKey;
        if (isset($dimension->valueLabelTranslationKeys[$lookupKey])) {
            return $this->translator->trans(
                $dimension->valueLabelTranslationKeys[$lookupKey],
                [],
                $this->domainForKey($dimension->valueLabelTranslationKeys[$lookupKey]),
            );
        }
        if (isset($dimension->valueLabelTranslationKeys[$bucketKey])) {
            return $this->translator->trans(
                $dimension->valueLabelTranslationKeys[$bucketKey],
                [],
                $this->domainForKey($dimension->valueLabelTranslationKeys[$bucketKey]),
            );
        }
        if (isset($dimension->valueLabels[$lookupKey])) {
            return $dimension->valueLabels[$lookupKey];
        }
        if (isset($dimension->valueLabels[$bucketKey])) {
            return $dimension->valueLabels[$bucketKey];
        }

        if (AnalysisDimensionType::Boolean === $dimension->type) {
            return match ($bucketKey) {
                '1', 'true' => $this->translator->trans('action.yes', [], 'messages'),
                '0', 'false' => $this->translator->trans('action.no', [], 'messages'),
                default => $bucketKey,
            };
        }

        if (is_numeric($bucketKey) && isset($this->entityLabelsByDimension[$dimension->key])) {
            $entityId = (int) $bucketKey;

            return $this->entityLabelsByDimension[$dimension->key][$entityId] ?? $bucketKey;
        }

        if ('month' === $dimension->key && is_numeric($bucketKey)) {
            $month = max(1, min(12, (int) $bucketKey));

            return $this->formatDate(new \DateTimeImmutable(sprintf('2024-%02d-01', $month)), 'MMM') ?? (string) $month;
        }

        if ('calendar_month' === $dimension->key) {
            return $this->formatDate(ExplorerChronologicalAxis::firstDay(AnalysisDimensionGrain::CalendarMonth, $bucketKey), 'MMM y') ?? $bucketKey;
        }

        if ('calendar_quarter' === $dimension->key || 'calendar_week' === $dimension->key) {
            return $this->translator->trans('stats.analysis_explorer.bucket.'.$dimension->key, [
                'part' => (string) (int) substr($bucketKey, 4),
                'year' => substr($bucketKey, 0, 4),
            ], 'statistics');
        }

        if ('day' === $dimension->key && 1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $bucketKey, $matches)) {
            return $this->formatDate(new \DateTimeImmutable(sprintf('%s-%s-%s', $matches[1], $matches[2], $matches[3])), 'dd.MM.') ?? $bucketKey;
        }

        return $bucketKey;
    }

    public function dayLabelWithYear(string $bucketKey): string
    {
        return $this->formatDate(new \DateTimeImmutable($bucketKey), 'dd.MM.y') ?? $bucketKey;
    }

    private function formatDate(\DateTimeImmutable $date, string $pattern): ?string
    {
        $formatted = \IntlDateFormatter::formatObject($date, $pattern, $this->translator->getLocale());

        return false === $formatted || '' === $formatted ? null : $formatted;
    }

    /**
     * Adds entity labels for ids that have no row in the result, such as a reference hospital without cases (#1346).
     *
     * @param list<int> $ids
     */
    public function warmAdditionalEntityIds(string $dimensionKey, array $ids): void
    {
        if ([] === $ids || !$this->entityLabelResolver->supports($dimensionKey)) {
            return;
        }

        $this->entityLabelsByDimension[$dimensionKey] = ($this->entityLabelsByDimension[$dimensionKey] ?? [])
            + $this->entityLabelResolver->resolve($dimensionKey, $ids);
    }

    /**
     * @param array<string, list<int>> $idsByDimension
     */
    private function collectEntityId(array &$idsByDimension, string $dimensionKey, mixed $value): void
    {
        if (!$this->entityLabelResolver->supports($dimensionKey) || !is_numeric($value)) {
            return;
        }

        $idsByDimension[$dimensionKey] ??= [];
        $idsByDimension[$dimensionKey][] = (int) $value;
    }

    private function bucketKey(int|string|float|null $bucket): string
    {
        if (null === $bucket) {
            return '__null__';
        }

        return (string) $bucket;
    }

    private function domainForKey(string $key): string
    {
        if (str_starts_with($key, 'stats.') || str_starts_with($key, 'statistics.')) {
            return 'statistics';
        }

        if (
            str_starts_with($key, 'hospital.size.')
            || str_starts_with($key, 'hospital.tier.')
            || str_starts_with($key, 'hospital.location.')
            || str_starts_with($key, 'allocation.')
            || str_starts_with($key, 'allocations.')
            || str_starts_with($key, 'indication.')
        ) {
            return 'allocation';
        }

        return 'messages';
    }
}
