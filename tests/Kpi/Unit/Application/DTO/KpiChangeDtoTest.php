<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Unit\Application\DTO;

use App\Kpi\Application\DTO\KpiChangeDto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KpiChangeDtoTest extends TestCase
{
    /**
     * @return iterable<string, array{?float, bool, string}>
     */
    public static function tones(): iterable
    {
        yield 'more is better, up' => [2.0, false, 'success'];
        yield 'more is better, down' => [-2.0, false, 'danger'];
        yield 'lower is better, down' => [-0.5, true, 'success'];
        yield 'lower is better, up' => [0.5, true, 'danger'];
        yield 'no change' => [0.0, false, 'secondary'];
        yield 'no comparison' => [null, true, 'secondary'];
    }

    #[DataProvider('tones')]
    public function testToneFollowsTheDirectionThatIsBetter(?float $delta, bool $lowerIsBetter, string $tone): void
    {
        self::assertSame($tone, new KpiChangeDto($delta, KpiChangeDto::UNIT_COUNT, $lowerIsBetter)->tone());
    }
}
