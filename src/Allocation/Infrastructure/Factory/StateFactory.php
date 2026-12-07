<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\State;
use App\User\Domain\Factory\UserFactory;
use Faker\Provider\de_DE\Address;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<State>
 */
final class StateFactory extends PersistentObjectFactory
{
    private const int DATE_SPREAD_SECONDS = 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return State::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        $now = Clock::get()->now();

        return [
            'createdAt' => new \DateTimeImmutable('@'.($now->getTimestamp() - self::faker()->numberBetween(0, self::DATE_SPREAD_SECONDS)))->setTimezone($now->getTimezone()),
            'createdBy' => LazyValue::new(static fn (): object => UserFactory::new()->withoutAutorefresh()->randomOrCreate()),
            'name' => Address::state(),
        ];
    }
}
