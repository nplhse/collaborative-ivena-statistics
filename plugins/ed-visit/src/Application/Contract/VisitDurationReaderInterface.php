<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Contract;

/**
 * Durations of the ED visits of several hospitals for the widgets of the statistics overview (#2844). Every method uses
 * the visits of the given hospitals whose time anchor lies in the period, linked to an allocation or not. A duration
 * counts when both timestamps exist and it lies between 0 and ProcessInterval::MAX_PLAUSIBLE_MINUTES (both inclusive).
 */
interface VisitDurationReaderInterface
{
    public const string NOT_DOCUMENTED = VisitDistributionReaderInterface::NOT_DOCUMENTED;

    /**
     * ED admission → first physician contact.
     *
     * @param list<int> $hospitalIds
     *
     * @return array<int, array{visits: int, minutes: int}> hospital id => valid durations and the sum of their minutes;
     *                                                      hospitals without a valid duration are left out
     */
    public function admissionToPhysician(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array;

    /**
     * First physician contact → ED discharge, by the MTS category of the initial triage. The percentiles are continuous.
     * Categories without a valid duration are left out.
     *
     * @param list<int> $hospitalIds
     *
     * @return array<string, array{p10: float, q1: float, median: float, q3: float, p90: float, visits: array<int, int>}> category => percentiles over all hospitals in minutes, and valid durations by hospital id
     */
    public function physicianToDischargeByMtsCategory(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array;
}
