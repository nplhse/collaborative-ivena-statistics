<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query\FreeText;

use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Infrastructure\Query\FreeText\FreeTextCallSignQuery;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class FreeTextCallSignQueryTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /**
     * Fixture (invented call signs; every allocation ground transport without physician unless noted):
     *
     * | Note                          | Occurrences (prefix, separator, middle group)    |
     * |-------------------------------|--------------------------------------------------|
     * | RTW 3-82-1 kommt              | rtw, dash, 82                                    |
     * | Florian Musterstadt 3/83/2    | florian, slash, 83                               |
     * | nef 3 82 1 (with physician)   | nef, space, 82                                   |
     * | ktw4-85-1                     | ktw, dash, 85                                    |
     * | 3 - 82 - 2 und 2/83/4         | none, dash, 82 and none, slash, 83 (two in one)  |
     * | 3-82 / 1                      | none, mixed, 82                                  |
     * | Christoph 3-82-1              | rth, dash, 82                                    |
     * | NAW 2-82-1                    | naw, dash, 82                                    |
     * | ITW 2-81-1                    | itw, dash, 81                                    |
     * | RTH 2-80-1 (air transport)    | rth, dash, 80                                    |
     * | 12/03/80                      | none, slash, 3, date-like                        |
     * | Tel 06 41 12 34               | none: phone number                               |
     * | 100-82-1                      | none: first group too long                       |
     *
     * Expected: 11 notes, 1 with two call signs, 12 occurrences, 1 date-like; separators dash 7, slash 3, space 1,
     * mixed 1; prefixes none 4, florian 1, rtw 1, nef 1, ktw 1, naw 1, itw 1, rth 2.
     * Middle groups without the date-like one: 80 → 1, 81 → 1, 82 → 6, 83 → 2, 85 → 1.
     */
    public function testCountsCallSignsByVariantPrefixAndMiddleGroup(): void
    {
        self::bootKernel();
        $this->createFreeTextBase();
        $this->allocationWithNotes('RTW 3-82-1 kommt');
        $this->allocationWithNotes('Florian Musterstadt 3/83/2');
        $this->allocationWithNotes('nef 3 82 1', ['isWithPhysician' => true]);
        $this->allocationWithNotes('ktw4-85-1');
        $this->allocationWithNotes('3 - 82 - 2 und 2/83/4');
        $this->allocationWithNotes('3-82 / 1');
        $this->allocationWithNotes('Christoph 3-82-1');
        $this->allocationWithNotes('NAW 2-82-1');
        $this->allocationWithNotes('ITW 2-81-1');
        $this->allocationWithNotes('RTH 2-80-1', ['transportType' => AllocationTransportType::AIR]);
        $this->allocationWithNotes('12/03/80');
        $this->allocationWithNotes('Tel 06 41 12 34');
        $this->allocationWithNotes('100-82-1');
        $this->allocationWithNotes(null);

        $scope = new FreeTextEvaluationScope();
        $summary = $this->query()->summary($scope);

        self::assertSame([
            'total' => [
                'rows' => 11,
                'rows_with_several' => 1,
                'occurrences' => 12,
                'date_like' => 1,
                'separators' => ['dash' => 7, 'slash' => 3, 'space' => 1, 'mixed' => 1],
                'prefixes' => ['none' => 4, 'florian' => 1, 'rtw' => 1, 'nef' => 1, 'ktw' => 1, 'naw' => 1, 'itw' => 1, 'rth' => 2],
            ],
        ], $summary);

        $middle = $this->query()->middleGroups($scope);

        self::assertSame([80, 81, 82, 83, 85], array_keys($middle));
        self::assertSame(['total' => 1, 'prefixes' => ['none' => 0, 'florian' => 0, 'rtw' => 0, 'nef' => 0, 'ktw' => 0, 'naw' => 0, 'itw' => 0, 'rth' => 1], 'transport_types' => ['G' => 0, 'A' => 1, 'unknown' => 0], 'physician' => ['yes' => 0, 'no' => 1, 'unknown' => 0]], $middle[80]);
        self::assertSame(6, $middle[82]['total']);
        self::assertSame(['none' => 2, 'florian' => 0, 'rtw' => 1, 'nef' => 1, 'ktw' => 0, 'naw' => 1, 'itw' => 0, 'rth' => 1], $middle[82]['prefixes']);
        self::assertSame(['G' => 6, 'A' => 0, 'unknown' => 0], $middle[82]['transport_types']);
        self::assertSame(['yes' => 1, 'no' => 5, 'unknown' => 0], $middle[82]['physician']);
        self::assertSame(2, $middle[83]['total']);
        self::assertSame(['none' => 1, 'florian' => 1], array_filter($middle[83]['prefixes']));
        self::assertSame(1, $middle[85]['prefixes']['ktw']);
        self::assertSame(1, $middle[81]['prefixes']['itw']);
    }

    private function query(): FreeTextCallSignQuery
    {
        return self::getContainer()->get(FreeTextCallSignQuery::class);
    }
}
