<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

/**
 * Records the calls of the core into the callback hooks of the test bundle (#2891), so a test can check that the
 * core reaches a plugin's implementation. Static, because the test bundle is not in the dev container that the
 * static analysis reads; a test calls reset() first.
 */
final class InpatientStayHookCalls
{
    /** @var list<string> */
    private static array $calls = [];

    public static function record(string $call): void
    {
        self::$calls[] = $call;
    }

    /**
     * @return list<string>
     */
    public static function calls(): array
    {
        return self::$calls;
    }

    public static function reset(): void
    {
        self::$calls = [];
    }
}
