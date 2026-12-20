<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Review;

use App\Allocation\Application\FreeText\Review\VehicleDispatchAreaCandidates;
use PHPUnit\Framework\TestCase;

final class VehicleDispatchAreaCandidatesTest extends TestCase
{
    public function testAreasOfTheCodeComeFirstAndAllocationsAddTheirCount(): void
    {
        $candidates = VehicleDispatchAreaCandidates::of(
            [['id' => 1, 'name' => 'Main-Taunus', 'vehicles' => 3]],
            [['id' => 2, 'name' => 'Frankfurt', 'occurrences' => 5], ['id' => 1, 'name' => 'Main-Taunus', 'occurrences' => 2]],
        );

        self::assertSame([
            ['id' => 1, 'name' => 'Main-Taunus', 'vehicles' => 3, 'occurrences' => 2],
            ['id' => 2, 'name' => 'Frankfurt', 'vehicles' => 0, 'occurrences' => 5],
        ], $candidates);
    }

    public function testWithoutConfirmedSpellingsOnlyTheAllocationAreasRemain(): void
    {
        self::assertSame(
            [['id' => 2, 'name' => 'Frankfurt', 'vehicles' => 0, 'occurrences' => 5]],
            VehicleDispatchAreaCandidates::of([], [['id' => 2, 'name' => 'Frankfurt', 'occurrences' => 5]]),
        );
    }

    public function testNoAreasGiveNoCandidates(): void
    {
        self::assertSame([], VehicleDispatchAreaCandidates::of([], []));
    }
}
