<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Contract;

/**
 * Visits per value of one field and hospital, for the widgets of the statistics overview (#2844). Every method counts
 * the visits of the given hospitals whose time anchor lies in the period, linked to an allocation or not. A visit
 * without a value counts under NOT_DOCUMENTED. Hospitals without a visit are left out.
 */
interface VisitDistributionReaderInterface
{
    public const string NOT_DOCUMENTED = 'not_documented';

    /**
     * @param list<int> $hospitalIds
     *
     * @return array<int, array<string, int>> hospital id => MTS category => visits
     */
    public function byMtsCategory(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array;

    /**
     * @param list<int> $hospitalIds
     *
     * @return array<int, array<string, int>> hospital id => arrival mode => visits
     */
    public function byArrivalMode(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array;

    /**
     * An alias or merged code counts for its target. PHP turns a numeric code into an integer key.
     *
     * @param list<int> $hospitalIds
     *
     * @return array<int, array<array-key, int>> hospital id => code of the MTS indicator => visits
     */
    public function byMtsIndicator(array $hospitalIds, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toExclusive): array;
}
