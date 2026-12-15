<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Capacity;

use App\Storage\Application\Capacity\CapacityReference;
use App\Storage\Domain\Enum\CapacitySource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapacityReferenceTest extends TestCase
{
    /**
     * @return iterable<string, array{CapacitySource, int}>
     */
    public static function invalidReferences(): iterable
    {
        yield 'no source' => [CapacitySource::None, 1000];
        yield 'zero capacity' => [CapacitySource::Budget, 0];
    }

    #[DataProvider('invalidReferences')]
    public function testNeedsASourceAndAPositiveCapacity(CapacitySource $source, int $capacity): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('A capacity reference needs a source and a positive capacity.');

        new CapacityReference($source, $capacity, 10);
    }
}
