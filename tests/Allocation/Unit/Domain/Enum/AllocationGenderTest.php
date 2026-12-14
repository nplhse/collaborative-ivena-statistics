<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\AllocationGender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationGenderTest extends TestCase
{
    #[DataProvider('caseProvider')]
    public function testGetTypeReturnsValue(AllocationGender $case, string $value, string $label): void
    {
        self::assertSame($value, $case->getType());
        self::assertSame($label, $case->label());
    }

    public function testGetValuesReturnsAllValuesInOrder(): void
    {
        $expected = ['M', 'F', 'X'];
        self::assertSame($expected, AllocationGender::getValues());
    }

    /**
     * @return array<string, array{case: AllocationGender, value: string, label: string}>
     */
    public static function caseProvider(): array
    {
        return [
            'MALE' => ['case' => AllocationGender::MALE, 'value' => 'M', 'label' => 'label.gender.male'],
            'FEMALE' => ['case' => AllocationGender::FEMALE, 'value' => 'F', 'label' => 'label.gender.female'],
            'OTHER' => ['case' => AllocationGender::OTHER, 'value' => 'X', 'label' => 'label.gender.other'],
        ];
    }
}
