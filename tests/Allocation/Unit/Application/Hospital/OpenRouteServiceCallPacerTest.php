<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Hospital;

use App\Allocation\Application\Hospital\OpenRouteServiceCallPacer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class OpenRouteServiceCallPacerTest extends TestCase
{
    private const string START = '2026-05-15 10:00:00.000';

    private MockClock $clock;

    private OpenRouteServiceCallPacer $pacer;

    /**
     * @return iterable<string, array{bool, int, string}>
     */
    public static function pausesBetweenCalls(): iterable
    {
        yield 'the configured delay' => [true, 3500, '2026-05-15 10:00:03.500'];
        yield 'no pause before the first call' => [false, 3500, self::START];
        yield 'no pause when the delay is disabled' => [true, 0, self::START];
    }

    /**
     * @return iterable<string, array{?int, int, string}>
     */
    public static function pausesBeforeARetry(): iterable
    {
        yield 'as long as the server asks' => [30, 3500, '2026-05-15 10:00:30.000'];
        yield 'at most 60 seconds' => [3600, 3500, '2026-05-15 10:01:00.000'];
        yield 'the configured delay when the server names no time' => [null, 3500, '2026-05-15 10:00:03.500'];
        yield 'no pause when the server asks for none' => [0, 3500, self::START];
        yield 'no pause when the delay is disabled' => [30, 0, self::START];
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->clock = new MockClock(self::START);
        $this->pacer = new OpenRouteServiceCallPacer($this->clock);
    }

    #[DataProvider('pausesBetweenCalls')]
    public function testPausesBetweenCalls(bool $delayBeforeNextFetch, int $delayMs, string $expected): void
    {
        $this->pacer->pauseBetweenCalls($delayBeforeNextFetch, $delayMs);

        self::assertSame($expected, $this->clock->now()->format('Y-m-d H:i:s.v'));
    }

    #[DataProvider('pausesBeforeARetry')]
    public function testPausesBeforeARetry(?int $retryAfterSeconds, int $delayMs, string $expected): void
    {
        $this->pacer->pauseForRetryAfter($retryAfterSeconds, $delayMs);

        self::assertSame($expected, $this->clock->now()->format('Y-m-d H:i:s.v'));
    }
}
