<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Console\Command;

use App\Allocation\Application\Contracts\FreeTextNotesReaderInterface;
use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionPreview;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use App\Allocation\UI\Console\Command\ExtractFreeTextCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ExtractFreeTextCommandTest extends TestCase
{
    /**
     * Invented texts: 'MTK 3-83-1, Tel 0612 3456789' (one call sign with code), 'liegend' (none).
     * Expected: 2 filled texts, 1 with a call sign (50.0 %), 1 occurrence with a code (100.0 %), 1 distinct code;
     * neither the texts nor the call sign or the code appear in the output.
     */
    public function testPrintsCountsOnly(): void
    {
        $reader = new class implements FreeTextNotesReaderInterface {
            #[\Override]
            public function filledNotes(): iterable
            {
                yield 'MTK 3-83-1, Tel 0612 3456789';
                yield 'liegend';
            }
        };
        $tester = new CommandTester(new ExtractFreeTextCommand(new FreeTextExtractionPreview($reader, new FreeTextFactExtractor())));

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('extractor version '.FreeTextFactExtractor::VERSION, $display);
        self::assertStringContainsString('Allocations with a filled free text 2', $display);
        self::assertStringContainsString('… with at least one call sign 1 (50.0 %)', $display);
        self::assertStringContainsString('… with a regional code 1 (100.0 %)', $display);
        self::assertStringContainsString('Distinct regional codes 1', $display);
        self::assertStringContainsString('full 1', $display);
        self::assertStringContainsString('rtw 1', $display);
        self::assertStringContainsString('Nothing was written', $display);

        foreach (['MTK', '3-83-1', '0612', '3456789', 'liegend'] as $secret) {
            self::assertStringNotContainsString($secret, $display);
        }
    }

    public function testEmptyTableHasNoShares(): void
    {
        $reader = new class implements FreeTextNotesReaderInterface {
            #[\Override]
            public function filledNotes(): iterable
            {
                return [];
            }
        };
        $tester = new CommandTester(new ExtractFreeTextCommand(new FreeTextExtractionPreview($reader, new FreeTextFactExtractor())));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('… with at least one call sign 0 ', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }
}
