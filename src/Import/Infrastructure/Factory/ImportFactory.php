<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Factory;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Import>
 */
final class ImportFactory extends PersistentObjectFactory
{
    #[\Override]
    public static function class(): string
    {
        return Import::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        return [
            // The (mocked) clock, not a random date: production code orders and filters imports by `created_at`
            // (deduplication keeper, upload cycles, KPI windows), so a test that depends on it sets it explicitly (#2209).
            'createdAt' => Clock::get()->now(),
            'createdBy' => LazyValue::new(static fn (): object => UserFactory::random()),
            'fileExtension' => 'csv',
            'fileMimeType' => self::faker()->randomElement(['text/csv', 'text/plain']),
            'filePath' => 'dummy/path',
            'fileSize' => self::faker()->numberBetween(1, 100000),
            'hospital' => LazyValue::new(static fn (): object => HospitalFactory::random()),
            'name' => self::faker()->sentence(5),
            'rowCount' => self::faker()->numberBetween(10, 2500),
            'runCount' => self::faker()->numberBetween(1, 10),
            'runTime' => self::faker()->numberBetween(100, 2000),
            'status' => self::faker()->randomElement(ImportStatus::cases()),
            // Encounter imports need encounter state (key generation, confirmation); tests create them explicitly.
            'type' => self::faker()->randomElement([ImportType::ALLOCATION, ImportType::CLOSURE]),
        ];
    }
}
