<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Allocation\Application\Filter\OptionalRelationFilter;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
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
            gender: self::parseGender($query->getString('gender')),
            urgency: self::parseUrgency($query->getString('urgency')),
            ageGroup: self::parseAgeGroup($query->getString('age_group')),
            department: StatisticsQueryValue::parsePositiveInt($query->getString('department')),
            speciality: StatisticsQueryValue::parsePositiveInt($query->getString('speciality')),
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

    /**
     * Whether a drawer value sets a filter. The drawer shows a value that sets none as empty.
     */
    public static function acceptsValue(string $key, string $value): bool
    {
        return match ($key) {
            'gender' => null !== self::parseGender($value),
            'urgency' => null !== self::parseUrgency($value),
            'age_group' => null !== self::parseAgeGroup($value),
            'department', 'speciality' => null !== StatisticsQueryValue::parsePositiveInt($value),
            'infection' => OptionalRelationFilter::fromQuery($value)->isActive(),
            default => null !== StatisticsQueryValue::optionalFlag($value),
        };
    }

    private static function parseGender(string $value): ?int
    {
        $code = StatisticsQueryValue::parsePositiveInt($value);

        return null === $code ? null : AllocationStatsGenderProjectionCode::tryFrom($code)?->value;
    }

    private static function parseAgeGroup(string $value): ?string
    {
        $key = trim($value);

        return '' !== $key && StatisticsAgeGroupFilter::isKnown($key) ? $key : null;
    }

    private static function parseUrgency(string $value): ?int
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

        return \is_string($value) ? StatisticsQueryValue::optionalFlag($value) : null;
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
