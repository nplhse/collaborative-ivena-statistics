<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\Enum;

use App\Import\Domain\Enum\ImportType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportTypeTest extends TestCase
{
    #[DataProvider('typeProvider')]
    public function testGetTypeReturnsTheStoredValue(ImportType $importType, string $expected): void
    {
        $type = $importType->getType();

        self::assertSame($expected, $type);
    }

    /**
     * @return iterable<string, array{ImportType, string}>
     */
    public static function typeProvider(): iterable
    {
        yield 'allocation' => [ImportType::ALLOCATION, 'Allocation'];
        yield 'closure' => [ImportType::CLOSURE, 'Closure'];
        yield 'encounter' => [ImportType::ENCOUNTER, 'Encounter'];
    }

    public function testGetValuesListsAllValuesInOrder(): void
    {
        $values = ImportType::getValues();

        self::assertSame(['Allocation', 'Closure', 'Encounter'], $values);
    }
}
