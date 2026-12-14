<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Allocation\Domain\Enum\ClosureCareLevel;
use App\Import\Application\Exception\ImportException;
use App\Import\Application\Mapping\ClosureCareLevelCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClosureCareLevelCatalogTest extends TestCase
{
    #[DataProvider('knownLabelProvider')]
    public function testResolvesKnownCareLevelLabels(string $label, ClosureCareLevel $expected): void
    {
        $catalog = new ClosureCareLevelCatalog();

        $careLevel = $catalog->resolve($label);

        self::assertSame($expected, $careLevel);
    }

    /**
     * @return iterable<string, array{string, ClosureCareLevel}>
     */
    public static function knownLabelProvider(): iterable
    {
        yield 'emergency care' => ['Notfallversorgung', ClosureCareLevel::EMERGENCY];
        yield 'inpatient care' => ['Stationäre Versorgung', ClosureCareLevel::INPATIENT];
        yield 'outpatient care' => ['Ambulante Versorgung', ClosureCareLevel::OUTPATIENT];
        yield 'other' => ['Sonstige', ClosureCareLevel::OTHER];
        yield 'case, umlauts and spaces normalized' => ['  STATIONÄRE   versorgung ', ClosureCareLevel::INPATIENT];
    }

    public function testUnknownCareLevelIsRejectedWithItsCode(): void
    {
        $catalog = new ClosureCareLevelCatalog();

        $exception = null;
        try {
            $catalog->resolve('Intensivversorgung');
        } catch (ImportException $caught) {
            $exception = $caught;
        }

        self::assertInstanceOf(ImportException::class, $exception, 'An unknown care level must reject the row.');
        self::assertSame('UNKNOWN_CARE_LEVEL', $exception->getCodeStr());
        self::assertSame('careLevel', $exception->getField());
        self::assertSame('Intensivversorgung', $exception->getValue());
    }
}
