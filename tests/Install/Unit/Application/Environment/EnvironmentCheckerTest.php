<?php

declare(strict_types=1);

namespace App\Tests\Install\Unit\Application\Environment;

use App\Install\Application\Environment\EnvironmentChecker;
use App\Install\Application\Environment\EnvironmentCheckItem;
use App\Install\Application\Environment\EnvironmentCheckProfile;
use App\Install\Application\Environment\EnvironmentCheckReport;
use App\Install\Application\Environment\EnvironmentCheckStatus;
use App\Shared\Infrastructure\Monitoring\Health\DatabaseHealthQuery;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvironmentCheckerTest extends TestCase
{
    private EnvironmentChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new EnvironmentChecker();
    }

    public function testProdProfileFailsWhenAppSecretMissing(): void
    {
        $report = $this->checker->check(
            EnvironmentCheckProfile::Prod,
            $this->validProdVariables(['APP_SECRET' => '']),
            true,
        );

        self::assertTrue($report->hasFailures());
        self::assertSame(
            EnvironmentCheckStatus::Fail,
            $this->statusFor($report, 'APP_SECRET'),
        );
    }

    public function testAReachableDatabaseIsOk(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn($this->createStub(Result::class));
        $checker = new EnvironmentChecker(new DatabaseHealthQuery($connection));

        $report = $checker->check(EnvironmentCheckProfile::Prod, $this->validProdVariables(), false);

        self::assertSame(EnvironmentCheckStatus::Ok, $this->statusFor($report, 'DATABASE_CONNECTION'));
        self::assertSame('reachable', $this->messageFor($report, 'DATABASE_CONNECTION'));
    }

    public function testAnUnreachableDatabaseFailsWithTheError(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willThrowException(
            new ConnectionException(PdoDriverException::new(new \PDOException('refused')), null),
        );
        $checker = new EnvironmentChecker(new DatabaseHealthQuery($connection));

        $report = $checker->check(EnvironmentCheckProfile::Prod, $this->validProdVariables(), false);

        self::assertSame(EnvironmentCheckStatus::Fail, $this->statusFor($report, 'DATABASE_CONNECTION'));
        self::assertSame('connection failed: An exception occurred in the driver: refused', $this->messageFor($report, 'DATABASE_CONNECTION'));
    }

    #[DataProvider('appHashKeyProvider')]
    public function testAppHashKeyStatus(EnvironmentCheckProfile $profile, string $value, EnvironmentCheckStatus $expected): void
    {
        $report = $this->checker->check($profile, $this->validProdVariables(['APP_HASH_KEY' => $value]), true);

        self::assertSame($expected, $this->statusFor($report, 'APP_HASH_KEY'));
    }

    /**
     * @return iterable<string, array{EnvironmentCheckProfile, string, EnvironmentCheckStatus}>
     */
    public static function appHashKeyProvider(): iterable
    {
        yield 'prod, not set' => [EnvironmentCheckProfile::Prod, '', EnvironmentCheckStatus::Fail];
        yield 'prod, 31 characters' => [EnvironmentCheckProfile::Prod, str_repeat('k', 31), EnvironmentCheckStatus::Fail];
        yield 'prod, 32 characters' => [EnvironmentCheckProfile::Prod, str_repeat('k', 32), EnvironmentCheckStatus::Ok];
        yield 'dev, not set' => [EnvironmentCheckProfile::Dev, '', EnvironmentCheckStatus::Warn];
    }

    public function testAMissingAppHashKeyPointsToTheRotationGuide(): void
    {
        $report = $this->checker->check(EnvironmentCheckProfile::Prod, $this->validProdVariables(['APP_HASH_KEY' => '']), true);

        self::assertStringContainsString('configuration.md#secrets-and-rotation', $this->messageFor($report, 'APP_HASH_KEY'));
    }

    public function testATooShortAppSecretPointsToTheRotationGuide(): void
    {
        $report = $this->checker->check(EnvironmentCheckProfile::Prod, $this->validProdVariables(['APP_SECRET' => str_repeat('s', 31)]), true);

        self::assertStringContainsString('configuration.md#secrets-and-rotation', $this->messageFor($report, 'APP_SECRET'));
    }

    #[DataProvider('defaultUriProvider')]
    public function testDefaultUriStatus(EnvironmentCheckProfile $profile, string $value, EnvironmentCheckStatus $expected): void
    {
        $report = $this->checker->check($profile, $this->validProdVariables(['DEFAULT_URI' => $value]), true);

        self::assertSame($expected, $this->statusFor($report, 'DEFAULT_URI'));
    }

    /**
     * @return iterable<string, array{EnvironmentCheckProfile, string, EnvironmentCheckStatus}>
     */
    public static function defaultUriProvider(): iterable
    {
        yield 'prod, not set' => [EnvironmentCheckProfile::Prod, '', EnvironmentCheckStatus::Fail];
        yield 'prod, http' => [EnvironmentCheckProfile::Prod, 'http://statistik.example.test', EnvironmentCheckStatus::Fail];
        yield 'prod, https on localhost' => [EnvironmentCheckProfile::Prod, 'https://localhost:8000', EnvironmentCheckStatus::Fail];
        yield 'prod, https on 127.0.0.1' => [EnvironmentCheckProfile::Prod, 'https://127.0.0.1:8000', EnvironmentCheckStatus::Fail];
        yield 'prod, https' => [EnvironmentCheckProfile::Prod, 'https://statistik.example.test', EnvironmentCheckStatus::Ok];
        yield 'dev, not set' => [EnvironmentCheckProfile::Dev, '', EnvironmentCheckStatus::Warn];
        yield 'dev, http on 127.0.0.1' => [EnvironmentCheckProfile::Dev, 'http://127.0.0.1:8000', EnvironmentCheckStatus::Ok];
    }

    #[DataProvider('legacyAppUrlProvider')]
    public function testALeftoverAppUrlAsksForTheRename(EnvironmentCheckProfile $profile, EnvironmentCheckStatus $expected): void
    {
        $report = $this->checker->check(
            $profile,
            $this->validProdVariables(['APP_URL' => 'https://coishub.example.test']),
            true,
        );

        self::assertSame($expected, $this->statusFor($report, 'APP_URL'));
        self::assertStringContainsString('rename it to DEFAULT_URI', $this->messageFor($report, 'APP_URL'));
    }

    /**
     * @return iterable<string, array{EnvironmentCheckProfile, EnvironmentCheckStatus}>
     */
    public static function legacyAppUrlProvider(): iterable
    {
        yield 'prod' => [EnvironmentCheckProfile::Prod, EnvironmentCheckStatus::Fail];
        yield 'beta' => [EnvironmentCheckProfile::Beta, EnvironmentCheckStatus::Fail];
        yield 'dev' => [EnvironmentCheckProfile::Dev, EnvironmentCheckStatus::Warn];
    }

    public function testAnEmptyAppUrlIsNotReported(): void
    {
        $report = $this->checker->check(EnvironmentCheckProfile::Prod, $this->validProdVariables(['APP_URL' => '']), true);

        foreach ($report->items as $item) {
            self::assertNotSame('APP_URL', $item->variable);
        }
    }

    public function testProdProfileWarnsWhenSentryDsnMissing(): void
    {
        $report = $this->checker->check(
            EnvironmentCheckProfile::Prod,
            $this->validProdVariables(['SENTRY_DSN' => '']),
            true,
        );

        self::assertFalse($report->hasFailures());
        self::assertTrue($report->hasWarnings());
        self::assertSame(
            EnvironmentCheckStatus::Warn,
            $this->statusFor($report, 'SENTRY_DSN'),
        );
    }

    public function testBetaProfileFailsWhenSentryDsnMissing(): void
    {
        $report = $this->checker->check(
            EnvironmentCheckProfile::Beta,
            $this->validProdVariables(['SENTRY_DSN' => '']),
            true,
        );

        self::assertTrue($report->hasFailures());
        self::assertSame(
            EnvironmentCheckStatus::Fail,
            $this->statusFor($report, 'SENTRY_DSN'),
        );
    }

    /**
     * @param array<string, string> $variables
     */
    #[DataProvider('devProfileProvider')]
    public function testDevProfileTreatsMissingProductionValuesAsWarnings(array $variables): void
    {
        $report = $this->checker->check(
            EnvironmentCheckProfile::Dev,
            $variables,
            true,
        );

        self::assertFalse($report->hasFailures());
        self::assertTrue($report->hasWarnings());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function devProfileProvider(): iterable
    {
        yield 'local defaults' => [[
            'APP_ENV' => 'dev',
            'APP_DEBUG' => '1',
            'APP_SECRET' => '',
            'DATABASE_URL' => 'postgresql://app:password@127.0.0.1:5432/app',
            'DEFAULT_URI' => 'http://127.0.0.1:8000',
            'MAILER_DSN' => 'null://null',
            'MAILER_FROM' => 'no-reply@localhost',
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default?auto_setup=0',
            'SENTRY_DSN' => '',
            'SENTRY_ENVIRONMENT' => '',
        ]];
    }

    public function testValidProdProfilePassesWithoutDatabaseCheck(): void
    {
        $report = $this->checker->check(
            EnvironmentCheckProfile::Prod,
            $this->validProdVariables(),
            true,
        );

        self::assertFalse($report->hasFailures());
        self::assertFalse($report->hasWarnings());
    }

    public function testATransportWhoseQueuesCannotBeReadIsAWarning(): void
    {
        $report = $this->checker->check(
            EnvironmentCheckProfile::Prod,
            $this->validProdVariables(['MESSENGER_TRANSPORT_DSN' => 'redis://localhost:6379/messages']),
            true,
        );

        self::assertSame(EnvironmentCheckStatus::Warn, $this->statusFor($report, 'MESSENGER_TRANSPORT_DSN'));
        self::assertFalse($report->hasFailures());
    }

    public function testBetaProfilePassesWithFullConfiguration(): void
    {
        $report = $this->checker->check(
            EnvironmentCheckProfile::Beta,
            $this->validProdVariables(['SENTRY_ENVIRONMENT' => 'beta']),
            true,
        );

        self::assertFalse($report->hasFailures());
        self::assertFalse($report->hasWarnings());
    }

    public function testReportDetectsWarningsAndFailures(): void
    {
        $report = new EnvironmentCheckReport([
            new EnvironmentCheckItem('APP_ENV', EnvironmentCheckStatus::Ok, 'ok'),
            new EnvironmentCheckItem('SENTRY_DSN', EnvironmentCheckStatus::Warn, 'warn'),
        ]);

        self::assertFalse($report->hasFailures());
        self::assertTrue($report->hasWarnings());

        $failed = new EnvironmentCheckReport([
            new EnvironmentCheckItem('APP_SECRET', EnvironmentCheckStatus::Fail, 'fail'),
        ]);

        self::assertTrue($failed->hasFailures());
        self::assertFalse($failed->hasWarnings());
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function validProdVariables(array $overrides = []): array
    {
        return array_merge([
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'APP_SECRET' => bin2hex(random_bytes(16)),
            'APP_HASH_KEY' => str_repeat('k', 32),
            'DATABASE_URL' => 'postgresql://app:password@db.example.test:5432/app',
            'DEFAULT_URI' => 'https://coishub.example.test',
            'MAILER_DSN' => 'smtp://user:pass@smtp.example.test:587',
            'MAILER_FROM' => 'no-reply@example.test',
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default?auto_setup=0',
            'SENTRY_DSN' => 'https://example@sentry.example.test/1',
            'SENTRY_ENVIRONMENT' => 'prod',
        ], $overrides);
    }

    private function messageFor(EnvironmentCheckReport $report, string $variable): string
    {
        foreach ($report->items as $item) {
            if ($item->variable === $variable) {
                return $item->message;
            }
        }

        self::fail(sprintf('Missing check result for %s', $variable));
    }

    private function statusFor(EnvironmentCheckReport $report, string $variable): EnvironmentCheckStatus
    {
        foreach ($report->items as $item) {
            if ($item->variable === $variable) {
                return $item->status;
            }
        }

        self::fail(sprintf('Missing check result for %s', $variable));
    }
}
