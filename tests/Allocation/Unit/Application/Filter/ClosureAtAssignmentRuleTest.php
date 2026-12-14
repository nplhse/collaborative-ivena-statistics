<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Filter;

use App\Allocation\Application\Filter\ClosureAtAssignmentRule;
use App\Allocation\Domain\Enum\ClosureAtAssignment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClosureAtAssignmentRuleTest extends TestCase
{
    public function testCareLevelConditionListsEveryCareLevel(): void
    {
        self::assertSame(
            "((cl.care_level = 'emergency' AND a.urgency IN (1))"
            ." OR (cl.care_level = 'inpatient' AND a.urgency IN (2))"
            ." OR (cl.care_level = 'outpatient' AND a.urgency IN (3))"
            ." OR (cl.care_level = 'other' AND a.urgency IN (1, 2, 3)))",
            ClosureAtAssignmentRule::careLevelClosesUrgency('cl.care_level', 'a.urgency'),
        );
    }

    #[DataProvider('queryValues')]
    public function testFromQueryIgnoresUnknownValues(?string $queryValue, ?ClosureAtAssignment $expected): void
    {
        $value = ClosureAtAssignmentRule::fromQuery($queryValue);

        self::assertSame($expected, $value);
    }

    /**
     * @return array<string, array{queryValue: ?string, expected: ?ClosureAtAssignment}>
     */
    public static function queryValues(): array
    {
        return [
            'known value' => ['queryValue' => 'open', 'expected' => ClosureAtAssignment::OPEN],
            'unknown value' => ['queryValue' => 'maybe', 'expected' => null],
            'missing value' => ['queryValue' => null, 'expected' => null],
        ];
    }
}
