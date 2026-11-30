<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Export;

use App\Shared\Application\Export\AttachmentDisposition;
use PHPUnit\Framework\TestCase;

final class AttachmentDispositionTest extends TestCase
{
    public function testASluggedFilenameNeedsNoFallback(): void
    {
        self::assertSame('attachment; filename=allocations-2026-11-30.csv', AttachmentDisposition::header('allocations-2026-11-30.csv'));
    }

    public function testQuotesLineBreaksAndUmlautsCannotBreakTheHeader(): void
    {
        // The quote and the line break would end the quoted filename or start a new header line (#1815).
        $header = AttachmentDisposition::header("Klinik \"Süd\"\nExport.csv");

        self::assertSame(
            'attachment; filename="Klinik _Sud__Export.csv"; filename*=utf-8\'\'Klinik%20%22S%C3%BCd%22%0AExport.csv',
            $header,
        );
    }

    public function testPathSeparatorsAndPercentSignsAreReplaced(): void
    {
        self::assertSame(
            'attachment; filename="a_b_c _ 100_.csv"; filename*=utf-8\'\'a_b_c%20_%20100%25.csv',
            AttachmentDisposition::header('a/b\\c / 100%.csv'),
        );
    }
}
