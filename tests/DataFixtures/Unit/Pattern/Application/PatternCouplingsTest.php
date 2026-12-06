<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Pattern\Application;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\DataFixtures\Pattern\Application\PatternCouplings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PatternCouplingsTest extends TestCase
{
    private const array OCCASIONS = ['Häuslicher Einsatz' => 0.60, 'Öffentlicher Raum' => 0.20, 'Verkehrsunfall' => 0.15, 'Arbeitsunfall' => 0.05];

    private const array INFECTIONS = ['Sonstiges' => 0.60, 'Influenza' => 0.05, 'V.a. COVID' => 0.05, 'MRSA' => 0.30];

    private const array HOURS = [0 => 2.0, 5 => 2.0, 6 => 2.0, 12 => 6.0];

    /**
     * @param array<string, float> $table
     * @param array<string, float> $expected
     */
    #[DataProvider('occasions')]
    public function testAccidentOccasionsBelongToInjuries(array $table, ?string $code, array $expected): void
    {
        self::assertSame($expected, PatternCouplings::occasions($table, $code));
    }

    /**
     * @param array<string, float> $expected
     */
    #[DataProvider('infections')]
    public function testRespiratoryCodesDrawInfluenzaMoreOften(?string $code, array $expected): void
    {
        self::assertSame($expected, PatternCouplings::infections(self::INFECTIONS, $code));
    }

    /**
     * @param array<int, float> $expected
     */
    #[DataProvider('weekdays')]
    public function testWeekendNightsGetMoreWeight(string $day, array $expected): void
    {
        self::assertEqualsWithDelta($expected, PatternCouplings::hours(self::HOURS, new \DateTimeImmutable($day)), 1e-9);
    }

    #[DataProvider('transportTimes')]
    public function testTransportTimesAreRoundedAndShorterForUrgencyThree(int $minutes, AllocationUrgency $urgency, bool $rounded, int $expected): void
    {
        self::assertSame($expected, PatternCouplings::transportMinutes($minutes, $urgency, $rounded));
    }

    /**
     * @return iterable<string, array{array<string, float>, ?string, array<string, float>}>
     */
    public static function occasions(): iterable
    {
        yield 'an injury keeps the whole table' => [self::OCCASIONS, '272', self::OCCASIONS];
        yield 'a syncope never comes from a traffic accident' => [self::OCCASIONS, '322', ['Häuslicher Einsatz' => 0.60, 'Öffentlicher Raum' => 0.20]];
        yield 'no indication' => [self::OCCASIONS, null, ['Häuslicher Einsatz' => 0.60, 'Öffentlicher Raum' => 0.20]];
        yield 'a table of accidents only stays as it is' => [['Verkehrsunfall' => 1.0], '322', ['Verkehrsunfall' => 1.0]];
    }

    /**
     * 0.05 × 5 = 0.25: influenza is a quarter of the weight 1.40, about 18 % instead of 5 %.
     *
     * @return iterable<string, array{?string, array<string, float>}>
     */
    public static function infections(): iterable
    {
        $respiratory = ['Sonstiges' => 0.60, 'Influenza' => 0.25, 'V.a. COVID' => 0.25, 'MRSA' => 0.30];
        yield '311' => ['311', $respiratory];
        yield '315' => ['315', $respiratory];
        yield 'other codes keep the table' => ['322', self::INFECTIONS];
        yield 'no indication' => [null, self::INFECTIONS];
    }

    /**
     * @return iterable<string, array{string, array<int, float>}>
     */
    public static function weekdays(): iterable
    {
        yield 'Friday' => ['2026-01-09', self::HOURS];
        yield 'Saturday' => ['2026-01-10', [0 => 2.6, 5 => 2.6, 6 => 2.0, 12 => 6.0]];
        yield 'Sunday' => ['2026-01-11', [0 => 2.6, 5 => 2.6, 6 => 2.0, 12 => 6.0]];
    }

    /**
     * @return iterable<string, array{int, AllocationUrgency, bool, int}>
     */
    public static function transportTimes(): iterable
    {
        yield 'urgency 1 as drawn' => [23, AllocationUrgency::EMERGENCY, false, 23];
        yield 'urgency 1 rounded' => [23, AllocationUrgency::EMERGENCY, true, 25];
        yield 'urgency 2 rounded' => [22, AllocationUrgency::INPATIENT, true, 20];
        yield 'urgency 3: 25 × 0.8 = 20' => [25, AllocationUrgency::OUTPATIENT, false, 20];
        yield 'urgency 3: 22 × 0.8 = 17.6, 18' => [22, AllocationUrgency::OUTPATIENT, false, 18];
        yield 'urgency 3: 18 rounded to 20' => [22, AllocationUrgency::OUTPATIENT, true, 20];
        yield 'never 0 minutes' => [1, AllocationUrgency::INPATIENT, true, 5];
        yield 'urgency 3: at least 1 minute' => [1, AllocationUrgency::OUTPATIENT, false, 1];
    }
}
