<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\Application;

use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowDestinationPoolSlice;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMapFeature;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowOriginSlice;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowUnshapedOrigins;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowDestinationPoolRow;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowOriginRow;
use App\Statistics\GeographicMap\Application\DTO\GeographicHospitalPin;
use App\Statistics\GeographicMap\Application\DTO\GeographicHospitalPinSet;
use App\Statistics\GeographicMap\Infrastructure\Query\GeographicDestinationHospitalRow;

final class CaseFlowPrivacySuppressor
{
    /**
     * The bars of the origins the viewer may see ({@see self::isOriginShown()}); all others are summed up as "Other".
     *
     * @param list<CaseFlowOriginRow> $rows
     * @param list<int>|null          $ownHospitalIds the viewer's own hospitals; null for administrators
     *
     * @return list<CaseFlowOriginSlice>
     */
    public function suppressOriginDistribution(array $rows, int $totalCases, ?array $ownHospitalIds): array
    {
        if ($totalCases <= 0) {
            return [];
        }

        $visible = [];
        $otherCount = 0;
        $otherEmergency = 0;
        $otherId = 0;

        foreach ($rows as $row) {
            if (!$this->isOriginShown($row, $ownHospitalIds)) {
                $otherCount += $row->caseCount;
                $otherEmergency += $row->emergencyCount;

                continue;
            }

            if (\count($visible) >= CaseFlowPrivacyPolicy::MAX_VISIBLE_ORIGINS) {
                $otherCount += $row->caseCount;
                $otherEmergency += $row->emergencyCount;

                continue;
            }

            $visible[] = new CaseFlowOriginSlice(
                $row->dispatchAreaId,
                $row->originName,
                $row->caseCount,
                $row->emergencyCount,
                false,
            );
        }

        if ($otherCount > 0) {
            $visible[] = new CaseFlowOriginSlice(
                $otherId,
                CaseFlowPrivacyPolicy::OTHER_ORIGIN_KEY,
                $otherCount,
                $otherEmergency,
                false,
            );
        }

        return $visible;
    }

    /**
     * Map cells for the origins the viewer may see ({@see self::isOriginShown()}). The others are left out, so the map
     * shows them like an area without cases: naming them would let the "Other" bar of the origin distribution, or the
     * share missing from 100 %, be traced back to a single origin (#1767). Shares stay against the total of all
     * origin rows.
     *
     * @param list<CaseFlowOriginRow> $rows
     * @param list<int>|null          $ownHospitalIds the viewer's own hospitals; null for administrators
     *
     * @return list<CaseFlowMapFeature>
     */
    public function buildMapFeatures(array $rows, int $totalCases, callable $geoKeyResolver, ?array $ownHospitalIds): array
    {
        if ($totalCases <= 0) {
            return [];
        }

        $features = [];
        foreach ($rows as $row) {
            if (!$this->isOriginShown($row, $ownHospitalIds)) {
                continue;
            }

            $features[] = new CaseFlowMapFeature(
                $row->dispatchAreaId,
                $row->originName,
                $geoKeyResolver($row->dispatchAreaId, $row->originName),
                $row->caseCount,
                ((float) $row->caseCount / (float) $totalCases) * 100.0,
                false,
            );
        }

        return $features;
    }

    /**
     * Origins an insight may name with their share of the emergencies: the emergencies are a cell of their own, so they
     * pass the cell rule as well (#3292).
     *
     * @param list<CaseFlowOriginRow> $rows
     * @param list<int>|null          $ownHospitalIds the viewer's own hospitals; null for administrators
     *
     * @return list<CaseFlowOriginRow>
     */
    public function originsWithShownEmergencies(array $rows, ?array $ownHospitalIds): array
    {
        return array_values(array_filter($rows, fn (CaseFlowOriginRow $row): bool => $this->isOriginShown($row, $ownHospitalIds)
            && (null === $ownHospitalIds || !CellSuppression::reason($row->emergencyCount, $row->emergencyHospitalIds, $ownHospitalIds) instanceof CellSuppressionReason)));
    }

    /**
     * An origin needs MIN_CASES_PER_CELL cases for every viewer. For viewers who are not administrators it follows the
     * cell rule as well, like the profile of the same origin (#3292): at least three hospitals, unless all are their own.
     *
     * @param list<int>|null $ownHospitalIds
     */
    private function isOriginShown(CaseFlowOriginRow $row, ?array $ownHospitalIds): bool
    {
        if ($row->caseCount < CaseFlowPrivacyPolicy::MIN_CASES_PER_CELL) {
            return false;
        }

        return null === $ownHospitalIds || !CellSuppression::reason($row->caseCount, $row->hospitalIds, $ownHospitalIds) instanceof CellSuppressionReason;
    }

    /**
     * Sums the cases of origins without a map polygon. They stay in the share denominator of the map features,
     * so this is the part of 100 % that the map cannot draw. No origin is named; a total below
     * MIN_CASES_PER_CELL is reported as suppressed without count or share.
     *
     * @param list<CaseFlowOriginRow>       $rows           same rows and total as buildMapFeatures()
     * @param callable(int, string): string $geoKeyResolver
     * @param callable(string): bool        $hasMapShape
     */
    public function summarizeUnshapedOrigins(
        array $rows,
        int $totalCases,
        callable $geoKeyResolver,
        callable $hasMapShape,
    ): CaseFlowUnshapedOrigins {
        if ($totalCases <= 0) {
            return new CaseFlowUnshapedOrigins();
        }

        $caseCount = 0;
        foreach ($rows as $row) {
            if (!$hasMapShape($geoKeyResolver($row->dispatchAreaId, $row->originName))) {
                $caseCount += $row->caseCount;
            }
        }

        if (0 === $caseCount) {
            return new CaseFlowUnshapedOrigins();
        }

        if ($caseCount < CaseFlowPrivacyPolicy::MIN_CASES_PER_CELL) {
            return new CaseFlowUnshapedOrigins(suppressed: true);
        }

        return new CaseFlowUnshapedOrigins(
            $caseCount,
            ((float) $caseCount / (float) $totalCases) * 100.0,
        );
    }

    /**
     * @param list<CaseFlowDestinationPoolRow> $rows
     * @param array<string, string>            $labelKeysByPoolKey
     *
     * @return list<CaseFlowDestinationPoolSlice>
     */
    public function suppressDestinationPools(array $rows, array $labelKeysByPoolKey): array
    {
        $visible = [];
        $suppressed = [];
        foreach ($rows as $row) {
            if ($row->caseCount >= CaseFlowPrivacyPolicy::MIN_CASES_PER_CELL
                && $row->hospitalCount >= CaseFlowPrivacyPolicy::MIN_HOSPITALS_PER_DESTINATION_POOL) {
                $visible[] = $row;
            } else {
                $suppressed[] = $row;
            }
        }

        // The merged pool must pass the same rule itself (#1860): its count is also the total minus the shown pools.
        // While it does not, the smallest shown pool joins it. Pools are disjoint (tier, location and size are
        // hospital attributes), so their hospital counts add up.
        usort($visible, static fn (CaseFlowDestinationPoolRow $a, CaseFlowDestinationPoolRow $b): int => $a->caseCount <=> $b->caseCount);
        while ([] !== $suppressed && [] !== $visible && !$this->passes($suppressed)) {
            $suppressed[] = array_shift($visible);
        }

        $shownKeys = array_map(static fn (CaseFlowDestinationPoolRow $row): string => $row->poolKey, $visible);
        $slices = [];
        foreach ($rows as $row) {
            if (!\in_array($row->poolKey, $shownKeys, true)) {
                continue;
            }

            $poolKey = '' === $row->poolKey ? 'unknown' : $row->poolKey;
            $slices[] = new CaseFlowDestinationPoolSlice(
                $poolKey,
                $labelKeysByPoolKey[$poolKey] ?? 'stats.case_flow.pool.unknown',
                $row->caseCount,
                $row->hospitalCount,
                false,
            );
        }

        $suppressedCount = array_sum(array_map(static fn (CaseFlowDestinationPoolRow $row): int => $row->caseCount, $suppressed));
        if ($suppressedCount > 0) {
            $slices[] = new CaseFlowDestinationPoolSlice(
                CaseFlowPrivacyPolicy::SUPPRESSED_POOL_KEY,
                'stats.case_flow.pool.suppressed',
                $suppressedCount,
                array_sum(array_map(static fn (CaseFlowDestinationPoolRow $row): int => $row->hospitalCount, $suppressed)),
                true,
            );
        }

        return $slices;
    }

    /**
     * @param list<CaseFlowDestinationPoolRow> $rows
     */
    private function passes(array $rows): bool
    {
        $cases = array_sum(array_map(static fn (CaseFlowDestinationPoolRow $row): int => $row->caseCount, $rows));
        $hospitals = array_sum(array_map(static fn (CaseFlowDestinationPoolRow $row): int => $row->hospitalCount, $rows));

        return 0 === $cases
            || ($cases >= CaseFlowPrivacyPolicy::MIN_CASES_PER_CELL && $hospitals >= CaseFlowPrivacyPolicy::MIN_HOSPITALS_PER_DESTINATION_POOL);
    }

    /**
     * Destination pins (#2516, ADR 044): a pin names a single hospital, so its count and share are shown only for the
     * viewer's own hospitals (with the Statistics permission) and to administrators; these pins come from the filtered
     * rows and need at least MIN_CASES_PER_CELL cases. For a restricted viewer, every other hospital gets a pin with
     * name and location only when it is a possible destination of the scope ($candidates, read without period, drawer
     * filter or cases), so a pin does not tell whether the hospital had any case in the selection. Those pins come
     * after the numbered ones, ordered by name, so their order does not rank them either. Hospitals without
     * coordinates get no pin; the omitted counts of a restricted viewer only count own hospitals.
     *
     * @param list<GeographicDestinationHospitalRow> $rows           destinations of the filtered population
     * @param list<int>|null                         $ownHospitalIds the viewer's own hospitals; null for administrators
     * @param list<GeographicDestinationHospitalRow> $candidates     possible destinations of the scope (for restricted viewers)
     */
    public function suppressDestinationHospitals(
        array $rows,
        int $totalCases,
        ?array $ownHospitalIds,
        ?int $selectedDispatchAreaId = null,
        array $candidates = [],
    ): GeographicHospitalPinSet {
        if ($totalCases <= 0) {
            return new GeographicHospitalPinSet([]);
        }

        $pins = [];
        $omittedInside = 0;
        $omittedOutside = 0;
        foreach ($rows as $row) {
            if (null !== $ownHospitalIds && !\in_array($row->hospitalId, $ownHospitalIds, true)) {
                continue;
            }

            $inside = $this->isInside($row, $selectedDispatchAreaId);
            $lat = $row->lat;
            $lng = $row->lng;
            if (null === $lat || null === $lng || $row->caseCount < CaseFlowPrivacyPolicy::MIN_CASES_PER_CELL) {
                if ($inside) {
                    ++$omittedInside;
                } else {
                    ++$omittedOutside;
                }

                continue;
            }

            $pins[] = new GeographicHospitalPin(
                $row->hospitalId,
                $row->name,
                $lat,
                $lng,
                $row->caseCount,
                ((float) $row->caseCount / (float) $totalCases) * 100.0,
                $row->tierCode,
                $row->locationCode,
                false,
                $inside,
            );
        }

        $pinsWithoutFigures = [];
        if (null !== $ownHospitalIds) {
            foreach ($candidates as $candidate) {
                if (\in_array($candidate->hospitalId, $ownHospitalIds, true) || null === $candidate->lat || null === $candidate->lng) {
                    continue;
                }

                $pinsWithoutFigures[] = new GeographicHospitalPin(
                    $candidate->hospitalId,
                    $candidate->name,
                    $candidate->lat,
                    $candidate->lng,
                    null,
                    null,
                    $candidate->tierCode,
                    $candidate->locationCode,
                    false,
                    $this->isInside($candidate, $selectedDispatchAreaId),
                );
            }
        }

        usort(
            $pinsWithoutFigures,
            static fn (GeographicHospitalPin $a, GeographicHospitalPin $b): int => [$a->name, $a->hospitalId] <=> [$b->name, $b->hospitalId],
        );

        return new GeographicHospitalPinSet([...$pins, ...$pinsWithoutFigures], $omittedInside, $omittedOutside);
    }

    private function isInside(GeographicDestinationHospitalRow $row, ?int $selectedDispatchAreaId): bool
    {
        return null === $selectedDispatchAreaId || $row->hospitalDispatchAreaId === $selectedDispatchAreaId;
    }
}
