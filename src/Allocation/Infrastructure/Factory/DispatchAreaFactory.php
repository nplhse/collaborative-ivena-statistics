<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Infrastructure\Faker\Provider\Area;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<DispatchArea>
 */
final class DispatchAreaFactory extends PersistentObjectFactory
{
    private const int DATE_SPREAD_SECONDS = 365 * 24 * 3600;

    private const int UPDATE_SPREAD_SECONDS = 182 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return DispatchArea::class;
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
            'updatedAt' => self::faker()->boolean(40)
                ? new \DateTimeImmutable('@'.($now->getTimestamp() - self::faker()->numberBetween(0, self::UPDATE_SPREAD_SECONDS)))->setTimezone($now->getTimezone())
                : null,
            'name' => Area::dispatchArea(),
            'state' => LazyValue::new(static fn (): object => StateFactory::new()->withoutAutorefresh()->randomOrCreate()),
        ];
    }
}
