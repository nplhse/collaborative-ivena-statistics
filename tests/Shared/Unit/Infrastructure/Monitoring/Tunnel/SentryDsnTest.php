<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Tunnel;

use App\Shared\Infrastructure\Monitoring\Tunnel\SentryDsn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SentryDsnTest extends TestCase
{
    private const string DSN = 'https://public@o1.ingest.de.sentry.io/42';

    public function testBuildsTheEnvelopeUrlOfTheProject(): void
    {
        self::assertSame('https://o1.ingest.de.sentry.io/api/42/envelope/', $this->dsn()->envelopeUrl());
    }

    public function testBuildsTheSecurityUrlWithEnvironmentAndRelease(): void
    {
        self::assertSame(
            'https://o1.ingest.de.sentry.io/api/42/security/?sentry_key=public&sentry_environment=beta&sentry_release=0.4.0',
            $this->dsn()->securityUrl('beta', '0.4.0'),
        );
        self::assertSame(
            'https://o1.ingest.de.sentry.io/api/42/security/?sentry_key=public',
            $this->dsn()->securityUrl('', null),
        );
    }

    public function testKeepsPortAndPathOfASelfHostedSentry(): void
    {
        self::assertSame('http://sentry.internal:9000/sentry/api/7/envelope/', SentryDsn::tryFrom('http://key@sentry.internal:9000/sentry/7')?->envelopeUrl());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidDsns(): iterable
    {
        yield 'none' => [null];
        yield 'empty' => ['  '];
        yield 'no key' => ['https://o1.ingest.sentry.io/42'];
        yield 'no project' => ['https://key@o1.ingest.sentry.io/'];
        yield 'project not numeric' => ['https://key@o1.ingest.sentry.io/abc'];
        yield 'other scheme' => ['ftp://key@o1.ingest.sentry.io/42'];
    }

    #[DataProvider('invalidDsns')]
    public function testRejectsInvalidDsns(?string $dsn): void
    {
        self::assertNull(SentryDsn::tryFrom($dsn));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function envelopeDsns(): iterable
    {
        yield 'same DSN' => [self::DSN, true];
        yield 'same DSN, trailing slash' => [self::DSN.'/', true];
        yield 'other project' => ['https://public@o1.ingest.de.sentry.io/43', false];
        yield 'other key' => ['https://other@o1.ingest.de.sentry.io/42', false];
        yield 'other host' => ['https://public@evil.example/42', false];
        yield 'other scheme' => ['http://public@o1.ingest.de.sentry.io/42', false];
        yield 'not a DSN' => ['nonsense', false];
    }

    #[DataProvider('envelopeDsns')]
    public function testMatchesOnlyTheSameProjectOnTheSameHost(string $envelopeDsn, bool $expected): void
    {
        self::assertSame($expected, $this->dsn()->matches($envelopeDsn));
    }

    private function dsn(): SentryDsn
    {
        $dsn = SentryDsn::tryFrom(self::DSN);
        self::assertInstanceOf(SentryDsn::class, $dsn);

        return $dsn;
    }
}
