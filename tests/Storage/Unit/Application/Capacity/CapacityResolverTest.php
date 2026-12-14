<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Capacity;

use App\Storage\Application\Capacity\BudgetCapacityProvider;
use App\Storage\Application\Capacity\CapacityResolver;
use App\Storage\Application\Capacity\FilesystemCapacityProvider;
use App\Storage\Application\Capacity\FilesystemSpace;
use App\Storage\Application\StorageSettings;
use App\Storage\Domain\Enum\CapacitySource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapacityResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, ?FilesystemSpace, ?CapacitySource}>
     */
    public static function configurations(): iterable
    {
        yield 'budget configured' => ['budget', 10_000, new FilesystemSpace(100_000, 1000), CapacitySource::Budget];
        yield 'filesystem configured' => ['filesystem', 10_000, new FilesystemSpace(100_000, 1000), CapacitySource::Filesystem];
        yield 'filesystem unknown falls back to the budget' => ['filesystem', 10_000, null, CapacitySource::Budget];
        yield 'filesystem unknown and no budget' => ['filesystem', 0, null, null];
        yield 'budget configured but not set' => ['budget', 0, new FilesystemSpace(100_000, 1000), null];
    }

    #[DataProvider('configurations')]
    public function testPicksTheConfiguredSourceAndFallsBackToTheBudget(string $source, int $budget, ?FilesystemSpace $filesystem, ?CapacitySource $expected): void
    {
        $settings = $this->settings($budget, $source);
        $resolver = new CapacityResolver($settings, [new BudgetCapacityProvider($settings), new FilesystemCapacityProvider()]);

        $reference = $resolver->resolve(4000, $filesystem);

        self::assertSame($expected, $reference?->source);
    }

    public function testHasNoReferenceWithoutProviders(): void
    {
        $resolver = new CapacityResolver($this->settings(10_000, 'budget'), []);

        $reference = $resolver->resolve(4000, null);

        self::assertNull($reference);
    }

    private function settings(int $budget, string $source): StorageSettings
    {
        return new StorageSettings(80, 90, 99, $budget, $source, 36);
    }
}
