<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\IndicationKey;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<IndicationRaw>
 */
final class IndicationRawFactory extends PersistentObjectFactory
{
    /** Spread of the default creation time before now: ten years, as in AllocationFactory. */
    private const int DATE_SPREAD_SECONDS = 10 * 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return IndicationRaw::class;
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

        $indicationCode = $faker->indicationCode();
        $indicationName = $faker->indicationName();
        // Up to ten years before the (mocked) clock, in whole seconds, as in AllocationFactory: the same seed and mocked
        // time give the same dates; Faker's dateTime() counted from the real time (#2216, ADR 021). The review worklist
        // orders by createdAt, so tests that check that order set it explicitly.
        $now = Clock::get()->now();
        $createdAt = new \DateTimeImmutable('@'.($now->getTimestamp() - $faker->numberBetween(0, self::DATE_SPREAD_SECONDS)))
            ->setTimezone($now->getTimezone());

        return [
            'createdAt' => $createdAt,
            'createdBy' => LazyValue::new(static fn (): object => UserFactory::randomOrCreate()),
            'code' => $indicationCode,
            'name' => $indicationName,
            'hash' => IndicationKey::hashFrom($indicationCode, $indicationName),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        self::faker()->addProvider(new \App\Allocation\Infrastructure\Faker\Provider\Indication(self::faker()));

        return $this;
    }
}
