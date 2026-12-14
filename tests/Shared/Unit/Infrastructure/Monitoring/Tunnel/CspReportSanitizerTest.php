<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Tunnel;

use App\Shared\Infrastructure\Monitoring\Tunnel\CspReportSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CspReportSanitizerTest extends TestCase
{
    public function testKeepsTheViolationAndDropsQueriesSamplesAndUnknownFields(): void
    {
        $body = json_encode(['csp-report' => [
            'document-uri' => 'https://stats.example/statistics/?hospital=12&token=secret#top',
            'referrer' => 'https://stats.example/login?_target_path=/x',
            'violated-directive' => 'script-src-elem',
            'effective-directive' => 'script-src-elem',
            'original-policy' => "default-src 'self'",
            'disposition' => 'report',
            'blocked-uri' => 'https://cdn.example/lib.js?v=1',
            'status-code' => 200,
            'source-file' => 'https://stats.example/app.js?h=abc',
            'line-number' => 12,
            'column-number' => 4,
            'script-sample' => 'alert("user@example.test")',
            'user-name' => 'someone',
        ]], \JSON_THROW_ON_ERROR);

        $sanitized = new CspReportSanitizer()->sanitize($body);

        self::assertNotNull($sanitized);
        self::assertSame(['csp-report' => [
            'document-uri' => 'https://stats.example/statistics/',
            'referrer' => 'https://stats.example/login',
            'violated-directive' => 'script-src-elem',
            'effective-directive' => 'script-src-elem',
            'original-policy' => "default-src 'self'",
            'disposition' => 'report',
            'blocked-uri' => 'https://cdn.example/lib.js',
            'status-code' => 200,
            'source-file' => 'https://stats.example/app.js',
            'line-number' => 12,
            'column-number' => 4,
        ]], json_decode($sanitized, true, 8, \JSON_THROW_ON_ERROR));
    }

    public function testKeepsKeywordsAsBlockedUri(): void
    {
        $body = '{"csp-report":{"document-uri":"https://stats.example/","violated-directive":"script-src","blocked-uri":"inline"}}';

        self::assertStringContainsString('"blocked-uri":"inline"', (string) new CspReportSanitizer()->sanitize($body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noReports(): iterable
    {
        yield 'no JSON' => ['csp'];
        yield 'JSON without report' => ['{"type":"csp-violation"}'];
        yield 'report without document' => ['{"csp-report":{"violated-directive":"script-src"}}'];
        yield 'report without directive' => ['{"csp-report":{"document-uri":"https://stats.example/"}}'];
        yield 'too deeply nested' => [str_repeat('[', 20).str_repeat(']', 20)];
    }

    #[DataProvider('noReports')]
    public function testRejectsBodiesThatAreNoCspReport(string $body): void
    {
        self::assertNull(new CspReportSanitizer()->sanitize($body));
    }
}
