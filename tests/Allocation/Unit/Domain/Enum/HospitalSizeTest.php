<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\HospitalSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HospitalSizeTest extends TestCase
{
    #[DataProvider('caseProvider')]
    public function testGetTypeReturnsValue(HospitalSize $case, string $value): void
    {
        self::assertSame($value, $case->getType());
    }

    public function testGetValuesReturnsAllValuesInOrder(): void
    {
        $expected = ['Small', 'Medium', 'Large'];
        self::assertSame($expected, HospitalSize::getValues());
    }

    /**
     * @return array<string, array{case: HospitalSize, value: string}>
     */
    public static function caseProvider(): array
    {
        return [
            'SMALL' => ['case' => HospitalSize::SMALL, 'value' => 'Small'],
            'MEDIUM' => ['case' => HospitalSize::MEDIUM, 'value' => 'Medium'],
            'LARGE' => ['case' => HospitalSize::LARGE, 'value' => 'Large'],
        ];
    }
}
