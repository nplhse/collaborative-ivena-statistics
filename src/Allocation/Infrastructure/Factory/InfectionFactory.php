<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\Infection;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Infection>
 */
final class InfectionFactory extends PersistentObjectFactory
{
    private const int DATE_SPREAD_SECONDS = 10 * 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return Infection::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        /**
         * @see App\Faker\Provider\Infection
         *
         * @var \Faker\Generator&\App\Allocation\Infrastructure\Faker\Provider\InfectionFakerMethods $faker
         */
        $faker = self::faker();

        $now = Clock::get()->now();

        return [
            'createdAt' => new \DateTimeImmutable('@'.($now->getTimestamp() - $faker->numberBetween(0, self::DATE_SPREAD_SECONDS)))->setTimezone($now->getTimezone()),
            'createdBy' => LazyValue::new(static fn (): object => UserFactory::randomOrCreate()),
            'name' => $faker->infection(),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        self::faker()->addProvider(new \App\Allocation\Infrastructure\Faker\Provider\Infection(self::faker()));

        return $this;
    }
}
