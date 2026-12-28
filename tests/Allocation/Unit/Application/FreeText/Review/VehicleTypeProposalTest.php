<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Review;

use App\Allocation\Application\FreeText\Review\VehicleTypeProposal;
use App\Allocation\Domain\Enum\VehicleType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VehicleTypeProposalTest extends TestCase
{
    /**
     * @param array<string, int> $prefixCounts
     */
    #[DataProvider('cases')]
    public function testProposesTheTypeWrittenMostOften(array $prefixCounts, VehicleType $stored, VehicleType $expected): void
    {
        self::assertSame($expected, VehicleTypeProposal::propose($prefixCounts, $stored));
    }

    /**
     * @return iterable<string, array{array<string, int>, VehicleType, VehicleType}>
     */
    public static function cases(): iterable
    {
        yield 'no prefix keeps the stored type' => [[], VehicleType::RTW, VehicleType::RTW];
        yield 'one prefix wins over the middle group' => [['nef' => 3], VehicleType::RTW, VehicleType::NEF];
        yield 'the more frequent prefix wins' => [['rtw' => 2, 'nef' => 5], VehicleType::UNKNOWN, VehicleType::NEF];
        yield 'NKTW and KTW add up' => [['nktw' => 2, 'ktw' => 2, 'rtw' => 3], VehicleType::RTW, VehicleType::KTW];
        yield 'a tie keeps the stored type' => [['rtw' => 4, 'nef' => 4], VehicleType::ITW, VehicleType::ITW];
        yield 'Florian names no type' => [['florian' => 9], VehicleType::KTW, VehicleType::KTW];
        yield 'an unknown prefix is ignored' => [['xyz' => 9, 'itw' => 1], VehicleType::RTW, VehicleType::ITW];
    }
}
