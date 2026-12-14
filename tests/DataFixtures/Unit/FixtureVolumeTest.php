<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit;

use App\DataFixtures\FixtureVolume;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FixtureVolumeTest extends TestCase
{
    /**
     * A preset sets applications per year; the count follows the months of the period, at least once (#865).
     */
    #[DataProvider('scenarioCounts')]
    public function testScenarioCountsFollowThePeriod(int $months, string $scenario, int $count): void
    {
        $volume = new FixtureVolume('test', [], $months, [], 1.0, 0.0, 740, false, scenarios: ['mci' => 1.0, 'icy-road' => 0.5, 'heat' => 0.0]);

        self::assertSame($count, $volume->scenarioCount($scenario));
    }

    /**
     * @return iterable<string, array{int, string, int}>
     */
    public static function scenarioCounts(): iterable
    {
        yield 'once a year, one year' => [12, 'mci', 1];
        yield 'once a year, two years' => [24, 'mci', 2];
        yield 'once a year, one month: at least once' => [1, 'mci', 1];
        yield 'every other year, two years' => [24, 'icy-road', 1];
        yield 'never' => [24, 'heat', 0];
        yield 'not in the preset' => [24, 'flu-wave', 0];
    }
}
