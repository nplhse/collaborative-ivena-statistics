<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Analysis;

use App\Import\Application\Analysis\RejectReasonClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RejectReasonClassifierTest extends TestCase
{
    /**
     * @param array<string, string> $row
     */
    #[DataProvider('messages')]
    public function testClassifiesFieldReasonAndValue(string $message, array $row, string $field, string $reason, string $value, bool $masked): void
    {
        $classified = new RejectReasonClassifier()->classify($message, $row);

        self::assertNotNull($classified);
        self::assertSame([$field, $reason, $value, $masked], [$classified->field, $classified->reason, $classified->value, $classified->masked]);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string, string, string, bool}>
     */
    public static function messages(): iterable
    {
        yield 'unknown department keeps the value' => ['REF_NOT_FOUND | Reference not found for "department" | field=department | value="Geriatrie"', [], 'department', 'REF_NOT_FOUND | Reference not found for "department"', 'Geriatrie', false];
        yield 'value with quotes and pipes is cut off as a whole' => ['REF_NOT_FOUND | Reference not found for "occasion" | field=occasion | value="A | "B""', [], 'occasion', 'REF_NOT_FOUND | Reference not found for "occasion"', 'A | "B"', false];
        yield 'dispatch area state message' => ['REF_NOT_FOUND | Reference not found for "state for dispatchArea" | field=state for dispatchArea | value="RD Nord"', [], 'state for dispatchArea', 'REF_NOT_FOUND | Reference not found for "state for dispatchArea"', 'RD Nord', false];
        yield 'validator message takes the value from the row' => ['assignment: This value should not be blank.', ['grund' => ''], 'assignment', 'This value should not be blank.', 'empty', true];
        yield 'PZC value from the row' => ['urgency: The value you selected is not a valid choice.', ['pzc' => '999'], 'urgency', 'The value you selected is not a valid choice.', '999', false];
        yield 'invalid date is masked' => ['INVALID_DATE | Invalid date/time for "createdAt" (expected d.m.Y H:i) | field=createdAt | value="31.02.2026 10:00"', [], 'createdAt', 'INVALID_DATE | Invalid date/time for "createdAt" (expected d.m.Y H:i)', 'present', true];
        yield 'age is masked' => ['age: This value should be between 0 and 130.', ['alter' => '150'], 'age', 'This value should be between 0 and 130.', 'present', true];
        yield 'case number is masked' => ['caseId: This value is too long. It should have 50 characters or less.', ['enr' => 'ENR-4711'], 'caseId', 'This value is too long. It should have 50 characters or less.', 'present', true];
        yield 'free text is masked' => ['notes: This value is too long.', ['freitext' => 'Max Mustermann'], 'notes', 'This value is too long.', 'present', true];
        yield 'empty free text' => ['notes: This value should not be blank.', ['freitext' => ''], 'notes', 'This value should not be blank.', 'empty', true];
        yield 'unknown field is masked' => ['Something odd happened', ['x' => 'secret'], '(unknown)', 'Something odd happened', 'empty', true];
    }

    public function testSameReasonWithDifferentValuesSharesTheReasonKey(): void
    {
        $classifier = new RejectReasonClassifier();
        $geriatrie = $classifier->classify('REF_NOT_FOUND | Reference not found for "department" | field=department | value="Geriatrie"', []);
        $palliativ = $classifier->classify('REF_NOT_FOUND | Reference not found for "department" | field=department | value="Palliativ"', []);

        self::assertNotNull($geriatrie);
        self::assertNotNull($palliativ);
        self::assertSame($geriatrie->reasonKey(), $palliativ->reasonKey());
        self::assertNotSame($geriatrie->valueKey(), $palliativ->valueKey());
    }

    public function testBlankMessagesAreIgnored(): void
    {
        self::assertNull(new RejectReasonClassifier()->classify('   ', []));
    }
}
