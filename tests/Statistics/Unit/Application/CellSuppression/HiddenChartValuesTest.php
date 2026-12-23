<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\CellSuppression;

use App\Statistics\Application\CellSuppression\HiddenChartValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HiddenChartValuesTest extends TestCase
{
    /** @return iterable<string, array{array<mixed>, array<mixed>, bool}> */
    public static function charts(): iterable
    {
        yield 'every value hidden' => [[null, null], ['< 10', '< 10'], true];
        yield 'hidden values and zeros' => [[null, 0, null], ['< 10', null, 'hidden'], true];
        yield 'one shown value' => [[null, 12, null], ['< 10', null, 'hidden'], false];
        yield 'zeros only' => [[0, 0], [null, null], false];
        yield 'values without data, nothing hidden' => [[null, null], [null, null], false];
        yield 'no labels at all' => [[0, 0], [], false];
        yield 'heatmap with hidden cells and zeros' => [[[null, 0], [0, null]], [['< 10', null], [null, '< 10']], true];
        yield 'one side of a comparison shown' => [[[null, null], [0.0, 12.5]], [['< 10', '< 10'], [null, null]], false];
    }

    /**
     * @param array<mixed> $values
     * @param array<mixed> $suppressedLabels
     */
    #[DataProvider('charts')]
    public function testAreAll(array $values, array $suppressedLabels, bool $expected): void
    {
        self::assertSame($expected, HiddenChartValues::areAll($values, $suppressedLabels));
    }
}
