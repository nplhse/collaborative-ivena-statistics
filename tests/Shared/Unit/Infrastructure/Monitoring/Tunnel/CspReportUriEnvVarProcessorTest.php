<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Tunnel;

use App\Shared\Infrastructure\Monitoring\Tunnel\CspReportUriEnvVarProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CspReportUriEnvVarProcessorTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function dsns(): iterable
    {
        yield 'Sentry used' => ['https://public@o1.ingest.de.sentry.io/42', '/monitoring/csp-report'];
        yield 'Sentry off' => ['', ''];
        yield 'invalid DSN' => ['nonsense', ''];
        yield 'not a string' => [null, ''];
    }

    #[DataProvider('dsns')]
    public function testReportsGoToTheApplicationOnlyWhileSentryIsUsed(mixed $dsn, string $expected): void
    {
        $value = new CspReportUriEnvVarProcessor()->getEnv('csp_report_uri', 'SENTRY_DSN', static fn (): mixed => $dsn);

        self::assertSame($expected, $value);
    }
}
