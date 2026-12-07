<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Infrastructure\Faker\Provider\MedicalSpecialities;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Speciality>
 */
final class SpecialityFactory extends PersistentObjectFactory
{
    private const int DATE_SPREAD_SECONDS = 10 * 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return Speciality::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        /**
         * @see App\Faker\Provider\MedicalSpecialities
         *
         * @var \Faker\Generator&\App\Allocation\Infrastructure\Faker\Provider\MedicalSpecialityFakerMethods $faker
         */
        $faker = self::faker();

        $now = Clock::get()->now();

        return [
            'createdAt' => new \DateTimeImmutable('@'.($now->getTimestamp() - $faker->numberBetween(0, self::DATE_SPREAD_SECONDS)))->setTimezone($now->getTimezone()),
            'createdBy' => LazyValue::new(static fn (): object => UserFactory::random()),
            'name' => $faker->medicalDepartment(),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        self::faker()->addProvider(new MedicalSpecialities(self::faker()));

        return $this;
    }
}
