<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Factory;

use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Domain\Enum\AssessmentAirway;
use App\Allocation\Domain\Enum\AssessmentBreathing;
use App\Allocation\Domain\Enum\AssessmentCirculation;
use App\Allocation\Domain\Enum\AssessmentDisability;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Assessment>
 */
final class AssessmentFactory extends PersistentObjectFactory
{
    private const int DATE_SPREAD_SECONDS = 10 * 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return Assessment::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        $now = Clock::get()->now();

        return [
            'airway' => self::faker()->randomElement(AssessmentAirway::cases()),
            'breathing' => self::faker()->randomElement(AssessmentBreathing::cases()),
            'circulation' => self::faker()->randomElement(AssessmentCirculation::cases()),
            'disability' => self::faker()->randomElement(AssessmentDisability::cases()),
            'createdAt' => new \DateTimeImmutable('@'.($now->getTimestamp() - self::faker()->numberBetween(0, self::DATE_SPREAD_SECONDS)))->setTimezone($now->getTimezone()),
        ];
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this
            // ->afterInstantiate(function(Assessment $assessment): void {})
        ;
    }
}
