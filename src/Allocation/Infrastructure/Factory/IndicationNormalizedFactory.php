<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\IndicationNormalized;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<IndicationNormalized>
 */
final class IndicationNormalizedFactory extends PersistentObjectFactory
{
    private const int DATE_SPREAD_SECONDS = 10 * 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return IndicationNormalized::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        /**
         * @see App\Faker\Provider\Indication
         *
         * @var \Faker\Generator&\App\Allocation\Infrastructure\Faker\Provider\IndicationFakerMethods $faker
         */
        $faker = self::faker();

        $now = Clock::get()->now();

        return [
            'createdAt' => new \DateTimeImmutable('@'.($now->getTimestamp() - $faker->numberBetween(0, self::DATE_SPREAD_SECONDS)))->setTimezone($now->getTimezone()),
            'createdBy' => LazyValue::new(static fn (): object => UserFactory::randomOrCreate()),
            'code' => $faker->indicationCode(),
            'name' => $faker->indicationName(),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        self::faker()->addProvider(new \App\Allocation\Infrastructure\Faker\Provider\Indication(self::faker()));

        return $this;
    }
}
