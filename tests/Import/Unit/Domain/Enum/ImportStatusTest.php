<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Enum;

use App\Import\Domain\Enum\ImportStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportStatusTest extends TestCase
{
    #[DataProvider('typeProvider')]
    public function testGetTypeReturnsTheStoredValue(ImportStatus $status, string $expected): void
    {
        $type = $status->getType();

        self::assertSame($expected, $type);
    }

    /**
     * @return iterable<string, array{ImportStatus, string}>
     */
    public static function typeProvider(): iterable
    {
        yield 'pending' => [ImportStatus::PENDING, 'Pending'];
        yield 'running' => [ImportStatus::RUNNING, 'Running'];
        yield 'completed' => [ImportStatus::COMPLETED, 'Completed'];
        yield 'failed' => [ImportStatus::FAILED, 'Failed'];
        yield 'cancelled' => [ImportStatus::CANCELLED, 'Cancelled'];
        yield 'partial' => [ImportStatus::PARTIAL, 'Partial'];
    }

    public function testGetValuesListsAllValuesInOrder(): void
    {
        $values = ImportStatus::getValues();

        self::assertSame(['Pending', 'Running', 'Completed', 'Failed', 'Cancelled', 'Partial'], $values);
    }

    #[DataProvider('isFinalProvider')]
    public function testIsFinal(ImportStatus $status, bool $expected): void
    {
        $isFinal = $status->isFinal();

        self::assertSame($expected, $isFinal);
    }

    /**
     * @return iterable<string, array{ImportStatus, bool}>
     */
    public static function isFinalProvider(): iterable
    {
        yield 'pending' => [ImportStatus::PENDING, false];
        yield 'running' => [ImportStatus::RUNNING, false];
        yield 'completed' => [ImportStatus::COMPLETED, true];
        yield 'failed' => [ImportStatus::FAILED, true];
        yield 'cancelled' => [ImportStatus::CANCELLED, true];
        yield 'partial' => [ImportStatus::PARTIAL, true];
    }
}
