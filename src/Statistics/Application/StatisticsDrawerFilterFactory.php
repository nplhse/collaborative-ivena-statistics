<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Allocation\Application\Filter\OptionalRelationFilter;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsDrawerFilterFactory
{
    /**
     * @param list<string> $ignoredKeys drawer keys the page does not offer, e.g. the subject's own dimension on
     *                                  Insights (#1041); a value in the URL is dropped silently
     */
    public function fromRequest(Request $request, array $ignoredKeys = []): StatisticsDrawerFilter
    {
        if ([] === $ignoredKeys) {
            return $this->fromQuery($request->query);
        }

        $query = clone $request->query;
        foreach ($ignoredKeys as $key) {
            $query->remove($key);
        }

        return $this->fromQuery($query);
    }

    /**
     * @param InputBag<string> $query
     */
    public function fromQuery(InputBag $query): StatisticsDrawerFilter
    {
        return new StatisticsDrawerFilter(
            gender: $this->parsePositiveInt($query->getString('gender')),
            urgency: $this->parseUrgency($query->getString('urgency')),
            ageGroup: $this->parseAgeGroup($query->getString('age_group')),
            department: $this->parsePositiveInt($query->getString('department')),
            speciality: $this->parsePositiveInt($query->getString('speciality')),
            requiresResus: $this->parseOptionalBoolean($query, 'requiresResus'),
            requiresCathlab: $this->parseOptionalBoolean($query, 'requiresCathlab'),
            isVentilated: $this->parseOptionalBoolean($query, 'isVentilated'),
            isShock: $this->parseOptionalBoolean($query, 'isShock'),
            isCpr: $this->parseOptionalBoolean($query, 'isCPR'),
            isPregnant: $this->parseOptionalBoolean($query, 'isPregnant'),
            isWorkAccident: $this->parseOptionalBoolean($query, 'isWorkAccident'),
            isInfectious: $this->parseInfectiousPresence($query),
            infection: $this->parseInfectiousId($query),
            departmentWasClosed: $this->parseOptionalBoolean($query, 'departmentWasClosed'),
        );
    }

    private function parseAgeGroup(string $value): ?string
    {
        $key = $this->parseNonEmptyString($value);

        return null !== $key && StatisticsAgeGroupFilter::isKnown($key) ? $key : null;
    }

    private function parsePositiveInt(string $value): ?int
    {
        $trimmed = trim($value);
        if ('' === $trimmed || !ctype_digit($trimmed)) {
            return null;
        }

        $int = (int) $trimmed;

        return $int > 0 ? $int : null;
    }

    private function parseNonEmptyString(string $value): ?string
    {
        $trimmed = trim($value);

        return '' !== $trimmed ? $trimmed : null;
    }

    private function parseUrgency(string $value): ?int
    {
        return AllocationUrgency::tryFromQueryValue($value)?->value;
    }

    /**
     * @param InputBag<string> $query
     */
    private function parseOptionalBoolean(InputBag $query, string $key): ?bool
    {
        if (!\in_array($key, StatisticsQueryKeys::DRAWER_FILTERS, true) || !$query->has($key)) {
            return null;
        }

        $value = $query->get($key);
        if (null === $value || '' === $value) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param InputBag<string> $query
     */
    private function parseInfectiousPresence(InputBag $query): ?bool
    {
        $fromInfection = OptionalRelationFilter::fromQuery($query->getString('infection'));
        if ($fromInfection->isActive()) {
            return 1 === $fromInfection->toPresenceAndId()[0];
        }

        return $this->parseOptionalBoolean($query, 'isInfectious');
    }

    /**
     * @param InputBag<string> $query
     */
    private function parseInfectiousId(InputBag $query): ?int
    {
        return OptionalRelationFilter::fromQuery($query->getString('infection'))->equalsId;
    }
}
