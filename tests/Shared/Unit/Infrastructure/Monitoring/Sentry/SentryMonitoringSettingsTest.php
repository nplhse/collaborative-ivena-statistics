<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SentryMonitoringSettingsTest extends TestCase
{
    #[DataProvider('missingDsns')]
    public function testDisabledWithoutDsn(?string $dsn): void
    {
        $settings = new SentryMonitoringSettings($dsn, 'eu');

        self::assertFalse($settings->isEnabled());
        self::assertNull($settings->location());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function missingDsns(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'blank' => ['  '];
    }

    #[DataProvider('dsnHosts')]
    public function testDerivesTheLocationFromTheDsnHost(string $dsn, string $location): void
    {
        self::assertSame($location, new SentryMonitoringSettings($dsn)->location());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dsnHosts(): iterable
    {
        yield 'EU region' => ['https://abc@o123.ingest.de.sentry.io/456', 'eu'];
        yield 'US region' => ['https://abc@o123.ingest.us.sentry.io/456', 'us'];
        yield 'US default host' => ['https://abc@o123.ingest.sentry.io/456', 'us'];
        yield 'self-hosted' => ['https://abc@sentry.example.org/7', 'self_hosted'];
    }

    public function testAConfiguredLocationWins(): void
    {
        $settings = new SentryMonitoringSettings('https://abc@sentry.example.org/7', 'EU');

        self::assertSame('eu', $settings->location());
    }

    public function testAnUnknownConfiguredLocationFallsBackToTheDsnHost(): void
    {
        $settings = new SentryMonitoringSettings('https://abc@sentry.example.org/7', 'unknown');

        self::assertSame('self_hosted', $settings->location());
    }

    public function testTheBrowserDsnDropsTheSecretOfALegacyDsn(): void
    {
        self::assertSame('https://public@o1.ingest.de.sentry.io/7', new SentryMonitoringSettings(' https://public:secret@o1.ingest.de.sentry.io/7 ')->browserDsn());
        self::assertSame('https://public@o1.ingest.de.sentry.io/7', new SentryMonitoringSettings('https://public@o1.ingest.de.sentry.io/7')->browserDsn());
        self::assertSame('https://public:secret@o1.ingest.de.sentry.io/7', new SentryMonitoringSettings('https://public:secret@o1.ingest.de.sentry.io/7')->dsn(), 'the server keeps the full DSN');
        self::assertNull(new SentryMonitoringSettings(null)->browserDsn());
    }
}
