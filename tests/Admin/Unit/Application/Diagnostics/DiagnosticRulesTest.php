<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\Application\Diagnostics;

use App\Admin\Application\Diagnostics\DiagnosticRules;
use App\Admin\Application\Diagnostics\DiagnosticStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiagnosticRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, DiagnosticStatus}>
     */
    public static function uploadLimits(): iterable
    {
        // 15M parsed the PHP way is 15 × 1024 × 1024 bytes.
        yield 'equal' => ['15M', false, DiagnosticStatus::Ok];
        yield 'larger, other unit' => ['1G', false, DiagnosticStatus::Ok];
        yield 'smaller' => ['10M', false, DiagnosticStatus::Warning];
        yield 'one byte short' => [(string) (15 * 1024 * 1024 - 1), false, DiagnosticStatus::Warning];
        yield 'zero for upload_max_filesize' => ['0', false, DiagnosticStatus::Warning];
        yield 'zero for post_max_size means no limit' => ['0', true, DiagnosticStatus::Ok];
    }

    #[DataProvider('uploadLimits')]
    public function testUploadLimitIsComparedWithTheImportLimit(string $phpValue, bool $zeroIsUnlimited, DiagnosticStatus $expected): void
    {
        self::assertSame($expected, DiagnosticRules::uploadLimit($phpValue, '15M', $zeroIsUnlimited));
    }

    public function testDebugWarnsOnlyInProduction(): void
    {
        self::assertSame(DiagnosticStatus::Warning, DiagnosticRules::debug(true, 'prod'));
        self::assertSame(DiagnosticStatus::Info, DiagnosticRules::debug(true, 'dev'));
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::debug(false, 'prod'));
    }

    public function testOpcacheWarnsOnlyInProduction(): void
    {
        self::assertSame(DiagnosticStatus::Warning, DiagnosticRules::opcache(false, 'prod'));
        self::assertSame(DiagnosticStatus::Info, DiagnosticRules::opcache(false, 'dev'));
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::opcache(true, 'prod'));
    }

    public function testAMissingRequiredExtensionIsAnErrorAndAMissingOptionalOneAWarning(): void
    {
        self::assertSame(DiagnosticStatus::Error, DiagnosticRules::extension(false, required: true));
        self::assertSame(DiagnosticStatus::Warning, DiagnosticRules::extension(false, required: false));
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::extension(true, required: true));
    }

    public function testClockSkewAboveFiveSecondsInEitherDirectionWarns(): void
    {
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::clockSkew(5.0));
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::clockSkew(-5.0));
        self::assertSame(DiagnosticStatus::Warning, DiagnosticRules::clockSkew(5.1));
        self::assertSame(DiagnosticStatus::Warning, DiagnosticRules::clockSkew(-5.1));
    }

    public function testPendingMigrationsAndSchemaChangesWarn(): void
    {
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::pendingMigrations(0));
        self::assertSame(DiagnosticStatus::Warning, DiagnosticRules::pendingMigrations(1));
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::schemaChanges(0));
        self::assertSame(DiagnosticStatus::Warning, DiagnosticRules::schemaChanges(3));
    }

    public function testADirectoryThatIsNotWritableIsAnError(): void
    {
        self::assertSame(DiagnosticStatus::Ok, DiagnosticRules::directory(exists: true, writable: true));
        self::assertSame(DiagnosticStatus::Error, DiagnosticRules::directory(exists: true, writable: false));
        self::assertSame(DiagnosticStatus::Info, DiagnosticRules::directory(exists: false, writable: false), 'created when first needed');
    }
}
