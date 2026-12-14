<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\AllocationUrgency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationUrgencyTest extends TestCase
{
    #[DataProvider('caseProvider')]
    public function testGetTypeReturnsValue(AllocationUrgency $case, int $value, string $label): void
    {
        self::assertSame($value, $case->getType());
        self::assertSame($label, $case->label());
    }

    public function testGetValuesReturnsAllValuesInOrder(): void
    {
        self::assertSame([1, 2, 3], AllocationUrgency::getValues());
    }

    #[DataProvider('queryValueProvider')]
    public function testTryFromQueryValueAcceptsOnlyDigitsAndIntegers(mixed $queryValue, ?AllocationUrgency $expected): void
    {
        $urgency = AllocationUrgency::tryFromQueryValue($queryValue);

        self::assertSame($expected, $urgency);
    }

    /**
     * @return array<string, array{queryValue: mixed, expected: ?AllocationUrgency}>
     */
    public static function queryValueProvider(): array
    {
        return [
            'numeric string' => ['queryValue' => '1', 'expected' => AllocationUrgency::EMERGENCY],
            'numeric string with spaces' => ['queryValue' => ' 2 ', 'expected' => AllocationUrgency::INPATIENT],
            'integer' => ['queryValue' => 3, 'expected' => AllocationUrgency::OUTPATIENT],
            'unknown number' => ['queryValue' => '4', 'expected' => null],
            'case name' => ['queryValue' => 'emergency', 'expected' => null],
            'empty string' => ['queryValue' => '', 'expected' => null],
            'only spaces' => ['queryValue' => '  ', 'expected' => null],
            'null' => ['queryValue' => null, 'expected' => null],
            'float' => ['queryValue' => 4.5, 'expected' => null],
            'array' => ['queryValue' => ['1'], 'expected' => null],
        ];
    }

    /**
     * @return array<string, array{case: AllocationUrgency, value: int, label: string}>
     */
    public static function caseProvider(): array
    {
        return [
            'Emergency care' => ['case' => AllocationUrgency::EMERGENCY, 'value' => 1, 'label' => 'label.urgency.emergency'],
            'Inpatient care' => ['case' => AllocationUrgency::INPATIENT, 'value' => 2, 'label' => 'label.urgency.inpatient'],
            'Outpatient care' => ['case' => AllocationUrgency::OUTPATIENT, 'value' => 3, 'label' => 'label.urgency.outpatient'],
        ];
    }
}
