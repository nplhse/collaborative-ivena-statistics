<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Capacity;

use App\Storage\Application\Capacity\BudgetCapacityProvider;
use App\Storage\Application\Capacity\CapacityReference;
use App\Storage\Application\Capacity\FilesystemSpace;
use App\Storage\Application\StorageSettings;
use App\Storage\Domain\Enum\CapacitySource;
use PHPUnit\Framework\TestCase;

final class BudgetCapacityProviderTest extends TestCase
{
    public function testComparesTheBudgetWithTheMeasuredUsage(): void
    {
        $provider = new BudgetCapacityProvider($this->settings(budget: 10_000));

        $reference = $provider->provide(4000, new FilesystemSpace(100_000, 1000));

        self::assertEquals(new CapacityReference(CapacitySource::Budget, 10_000, 4000), $reference);
    }

    public function testHasNoReferenceWithoutABudget(): void
    {
        $provider = new BudgetCapacityProvider($this->settings(budget: 0));

        $reference = $provider->provide(4000, null);

        self::assertNull($reference);
    }

    private function settings(int $budget): StorageSettings
    {
        return new StorageSettings(80, 90, 99, $budget, 'budget', 36);
    }
}
