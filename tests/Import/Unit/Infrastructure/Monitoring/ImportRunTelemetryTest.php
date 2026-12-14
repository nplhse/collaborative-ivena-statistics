<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Monitoring;

use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Monitoring\ImportRunTelemetry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each import type is its own job_run job (ADR 018, #1070).
 */
final class ImportRunTelemetryTest extends TestCase
{
    #[DataProvider('jobProvider')]
    public function testEachImportTypeNamesItsJob(ImportType $type, string $expected): void
    {
        $job = ImportRunTelemetry::jobFor($type);

        self::assertSame($expected, $job);
    }

    /**
     * @return iterable<string, array{ImportType, string}>
     */
    public static function jobProvider(): iterable
    {
        yield 'allocation' => [ImportType::ALLOCATION, 'allocation_import'];
        yield 'closure' => [ImportType::CLOSURE, 'closure_import'];
        yield 'encounter' => [ImportType::ENCOUNTER, 'encounter_import'];
    }

    public function testEveryImportTypeHasItsOwnJob(): void
    {
        $types = ImportType::cases();

        $jobs = array_map(ImportRunTelemetry::jobFor(...), $types);

        self::assertSame($jobs, array_values(array_unique($jobs)));
    }
}
