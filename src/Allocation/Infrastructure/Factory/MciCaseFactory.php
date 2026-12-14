<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Import\Infrastructure\Factory\ImportFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<MciCase>
 */
final class MciCaseFactory extends PersistentObjectFactory
{
    /** Spread of the default creation time before now: ten years, as Faker's former `dateTimeThisDecade()`. */
    private const int DATE_SPREAD_SECONDS = 10 * 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return MciCase::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        // Up to ten years before the (mocked) clock, in whole seconds: the same seed and mocked time give the same
        // dates. Faker's own date methods count from the real time instead (#2215, ADR 021).
        $now = Clock::get()->now();
        $createdAt = new \DateTimeImmutable('@'.($now->getTimestamp() - self::faker()->numberBetween(0, self::DATE_SPREAD_SECONDS)))
            ->setTimezone($now->getTimezone());
        $arrivalAt = $createdAt->add(new \DateInterval('PT'.self::faker()->numberBetween(1, 60).'M'));

        return [
            'arrivalAt' => $arrivalAt,
            'createdAt' => $createdAt,
            'dispatchArea' => LazyValue::new(static fn (): object => DispatchAreaFactory::random()),
            'state' => LazyValue::new(static fn (): object => StateFactory::random()),
            'import' => LazyValue::new(static fn (): object => ImportFactory::random()),
            'hospital' => LazyValue::new(static fn (): object => HospitalFactory::random()),

            'mciId' => self::faker()->sha1(),
            'mciTitle' => self::faker()->sentence(3),

            'gender' => self::faker()->boolean(70) ? self::faker()->randomElement(AllocationGender::cases()) : null,
            'age' => self::faker()->boolean(70) ? self::faker()->numberBetween(1, 99) : null,

            'requiresResus' => self::faker()->boolean(60) ? self::faker()->boolean() : null,
            'requiresCathlab' => self::faker()->boolean(60) ? self::faker()->boolean() : null,

            'isCPR' => self::faker()->boolean(60) ? self::faker()->boolean() : null,
            'isVentilated' => self::faker()->boolean(60) ? self::faker()->boolean() : null,
            'isShock' => self::faker()->boolean(60) ? self::faker()->boolean() : null,
            'isPregnant' => self::faker()->boolean(60) ? self::faker()->boolean() : null,
            'isWithPhysician' => self::faker()->boolean(60) ? self::faker()->boolean(13) : null,

            'transportType' => self::faker()->boolean(70) ? self::faker()->randomElement(AllocationTransportType::cases()) : null,
            'urgency' => self::faker()->boolean(70) ? self::faker()->randomElement(AllocationUrgency::cases()) : null,

            'speciality' => LazyValue::new(fn (): ?object => self::faker()->boolean(50) ? SpecialityFactory::randomOrCreate() : null),
            'department' => LazyValue::new(fn (): ?object => self::faker()->boolean(50) ? DepartmentFactory::randomOrCreate() : null),
            'departmentWasClosed' => self::faker()->boolean(40) ? self::faker()->boolean() : null,

            'occasion' => LazyValue::new(fn (): ?object => self::faker()->boolean(95) ? OccasionFactory::randomOrCreate() : null),
            'infection' => LazyValue::new(fn (): ?object => self::faker()->boolean(10) ? InfectionFactory::randomOrCreate() : null),

            'indicationRaw' => LazyValue::new(fn (): ?object => self::faker()->boolean(70) ? IndicationRawFactory::randomOrCreate() : null),
            'indicationNormalized' => LazyValue::new(fn (): ?object => self::faker()->boolean(70) ? IndicationNormalizedFactory::randomOrCreate() : null),
        ];
    }
}
