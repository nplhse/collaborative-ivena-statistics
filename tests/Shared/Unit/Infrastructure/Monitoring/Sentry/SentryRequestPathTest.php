<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\Sentry\SentryRequestPath;
use PHPUnit\Framework\TestCase;

/**
 * #2509: route parameters in the path of the current request become placeholders.
 */
final class SentryRequestPathTest extends TestCase
{
    public function testRouteParametersBecomePlaceholders(): void
    {
        $path = new SentryRequestPath();
        $path->record('/explore/user/Anna%20M%C3%BCller', ['username' => 'Anna Müller']);

        self::assertSame('https://example.test/explore/user/{username}', $path->template('https://example.test/explore/user/Anna%20M%C3%BCller'));
        self::assertSame('/explore/user/{username}', $path->template('/explore/user/Anna%20M%C3%BCller'));
    }

    public function testOnlyWholeSegmentsAreReplaced(): void
    {
        $path = new SentryRequestPath();
        $path->record('/admin/hospital/7/send-monthly-reminder', ['entityId' => 7, '_locale' => '']);

        self::assertSame('https://example.test/admin/hospital/{entityId}/send-monthly-reminder', $path->template('https://example.test/admin/hospital/7/send-monthly-reminder'));
    }

    public function testOtherUrlsAndRequestsWithoutARouteStayAsTheyAre(): void
    {
        $path = new SentryRequestPath();
        self::assertSame('https://example.test/reset-password/reset/abc', $path->template('https://example.test/reset-password/reset/abc'), 'nothing recorded');

        $path->record('/reset-password/reset/abc', ['token' => 'abc']);
        self::assertSame('https://example.test/other/abc', $path->template('https://example.test/other/abc'));
        self::assertSame('GET https://example.test/reset-password/reset/abc', $path->template('GET https://example.test/reset-password/reset/abc'), 'no URL');

        $path->reset();
        self::assertSame('https://example.test/reset-password/reset/abc', $path->template('https://example.test/reset-password/reset/abc'));
    }
}
