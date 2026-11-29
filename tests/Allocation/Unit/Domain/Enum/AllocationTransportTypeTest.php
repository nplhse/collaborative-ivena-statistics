<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\AllocationTransportType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationTransportTypeTest extends TestCase
{
    #[DataProvider('caseProvider')]
    public function testGetTypeReturnsValue(AllocationTransportType $case, string $value, string $label): void
    {
        self::assertSame($value, $case->getType());
        self::assertSame($label, $case->label());
    }

    public function testGetValuesReturnsAllValuesInOrder(): void
    {
        $expected = ['G', 'A'];
        self::assertSame($expected, AllocationTransportType::getValues());
    }

    /**
     * @return array<string, array{case: AllocationTransportType, value: string}>
     */
    public static function caseProvider(): array
    {
        return [
            'GROUND' => ['case' => AllocationTransportType::GROUND, 'value' => 'G', 'label' => 'label.transportType.ground'],
            'AIR' => ['case' => AllocationTransportType::AIR, 'value' => 'A', 'label' => 'label.transportType.air'],
        ];
    }
}
