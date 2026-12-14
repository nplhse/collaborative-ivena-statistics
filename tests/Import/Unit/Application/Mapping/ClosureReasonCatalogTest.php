<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Allocation\Domain\Enum\ClosureReason;
use App\Import\Application\Exception\ImportException;
use App\Import\Application\Mapping\ClosureReasonCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClosureReasonCatalogTest extends TestCase
{
    #[DataProvider('knownLabelProvider')]
    public function testResolvesKnownReasonLabels(string $label, ClosureReason $expected): void
    {
        $catalog = new ClosureReasonCatalog();

        $reason = $catalog->resolve($label);

        self::assertSame($expected, $reason);
    }

    /**
     * @return iterable<string, array{string, ClosureReason}>
     */
    public static function knownLabelProvider(): iterable
    {
        yield 'not specified is a category' => ['k.A.', ClosureReason::NOT_SPECIFIED];
        yield 'emergency department overload' => ['Überlastung der Notaufnahme', ClosureReason::EMERGENCY_DEPARTMENT_OVERLOAD];
        yield 'no bed capacity' => ['keine Bettenkapazitäten', ClosureReason::NO_BED_CAPACITY];
        yield 'technical fault' => ['Technische Störung', ClosureReason::TECHNICAL_FAULT];
        yield 'operating room notice' => ['OP-Meldung', ClosureReason::OPERATING_ROOM_NOTICE];
    }

    public function testUnknownReasonIsRejected(): void
    {
        $catalog = new ClosureReasonCatalog();

        $this->expectException(ImportException::class);

        $catalog->resolve('Nicht im Katalog');
    }
}
