<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Filter;

use App\Allocation\Application\Filter\OptionalRelationFilter;
use App\Allocation\Application\Filter\OptionalRelationFilterState as State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How apply() writes the conditions is tested against a real query in
 * Integration/Application/Export/AllocationListFilterApplicatorTest.
 */
final class OptionalRelationFilterTest extends TestCase
{
    /**
     * @param array{0: ?int, 1: ?int} $expectedPresenceAndId
     */
    #[DataProvider('queryProvider')]
    public function testFromQuery(?string $raw, bool $allowPresent, State $expectedState, ?int $expectedId, array $expectedPresenceAndId): void
    {
        $filter = OptionalRelationFilter::fromQuery($raw, $allowPresent);

        self::assertSame([$expectedState, $expectedId], [$filter->state, $filter->equalsId]);
    }

    /**
     * @param array{0: ?int, 1: ?int} $expectedPresenceAndId
     */
    #[DataProvider('queryProvider')]
    public function testToPresenceAndId(?string $raw, bool $allowPresent, State $expectedState, ?int $expectedId, array $expectedPresenceAndId): void
    {
        $filter = OptionalRelationFilter::fromQuery($raw, $allowPresent);

        self::assertSame($expectedPresenceAndId, $filter->toPresenceAndId());
    }

    #[DataProvider('presenceProvider')]
    public function testFromPresenceAndValuePrefersAConcreteId(?bool $present, ?int $id, State $expectedState): void
    {
        $filter = OptionalRelationFilter::fromPresenceAndValue($present, $id);

        self::assertSame($expectedState, $filter->state);
    }

    public function testOnlyAnUnsetFilterIsInactive(): void
    {
        self::assertFalse(OptionalRelationFilter::unset()->isActive());
        self::assertTrue(OptionalRelationFilter::fromQuery('none')->isActive());
    }

    /**
     * @return array<string, array{raw: ?string, allowPresent: bool, expectedState: State, expectedId: ?int, expectedPresenceAndId: array{0: ?int, 1: ?int}}>
     */
    public static function queryProvider(): array
    {
        return [
            'null' => ['raw' => null, 'allowPresent' => true, 'expectedState' => State::Unset, 'expectedId' => null, 'expectedPresenceAndId' => [null, null]],
            'empty' => ['raw' => ' ', 'allowPresent' => true, 'expectedState' => State::Unset, 'expectedId' => null, 'expectedPresenceAndId' => [null, null]],
            'zero' => ['raw' => '0', 'allowPresent' => true, 'expectedState' => State::Unset, 'expectedId' => null, 'expectedPresenceAndId' => [null, null]],
            'beyond the integer range' => ['raw' => '99999999999', 'allowPresent' => true, 'expectedState' => State::Unset, 'expectedId' => null, 'expectedPresenceAndId' => [null, null]],
            'unknown word' => ['raw' => 'some', 'allowPresent' => true, 'expectedState' => State::Unset, 'expectedId' => null, 'expectedPresenceAndId' => [null, null]],
            'none' => ['raw' => 'none', 'allowPresent' => true, 'expectedState' => State::Absent, 'expectedId' => null, 'expectedPresenceAndId' => [0, null]],
            'any' => ['raw' => 'any', 'allowPresent' => true, 'expectedState' => State::Present, 'expectedId' => null, 'expectedPresenceAndId' => [1, null]],
            'any where not allowed' => ['raw' => 'any', 'allowPresent' => false, 'expectedState' => State::Unset, 'expectedId' => null, 'expectedPresenceAndId' => [null, null]],
            'id' => ['raw' => '42', 'allowPresent' => true, 'expectedState' => State::Equals, 'expectedId' => 42, 'expectedPresenceAndId' => [1, 42]],
        ];
    }

    /**
     * @return array<string, array{present: ?bool, id: ?int, expectedState: State}>
     */
    public static function presenceProvider(): array
    {
        return [
            'id wins over absence' => ['present' => false, 'id' => 7, 'expectedState' => State::Equals],
            'present' => ['present' => true, 'id' => null, 'expectedState' => State::Present],
            'absent' => ['present' => false, 'id' => null, 'expectedState' => State::Absent],
            'nothing' => ['present' => null, 'id' => null, 'expectedState' => State::Unset],
            'zero id' => ['present' => null, 'id' => 0, 'expectedState' => State::Unset],
        ];
    }
}
