<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Console\Command;

use App\Allocation\Application\Contracts\FreeTextBackfillStoreInterface;
use App\Allocation\Application\Contracts\FreeTextNotesReaderInterface;
use App\Allocation\Application\Contracts\VehicleRegistryInterface;
use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionPreview;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use App\Allocation\Application\FreeText\Extraction\VehicleKey;
use App\Allocation\UI\Console\Command\ExtractFreeTextCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ExtractFreeTextCommandTest extends TestCase
{
    /**
     * Invented texts: 'MTK 3-83-1, Tel 0612 3456789' (one call sign with code), 'liegend, MRSA, Isolation wegen
     * Fantasiekeim' (no call sign, MRSA, an unknown word in an infection pattern).
     * Expected: 2 filled texts, 1 with a call sign (50.0 %), 1 occurrence with a code (100.0 %), 1 distinct code;
     * 1 with a pathogen (50.0 %), 1 with a possible unknown pathogen (50.0 %), mrsa 1; neither the texts nor the call
     * sign, the code or the unknown word appear in the output.
     */
    public function testPrintsCountsOnly(): void
    {
        $reader = new class implements FreeTextNotesReaderInterface {
            #[\Override]
            public function filledNotes(): iterable
            {
                yield 'MTK 3-83-1, Tel 0612 3456789';
                yield 'liegend, MRSA, Isolation wegen Fantasiekeim';
            }
        };
        $tester = $this->tester($reader);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('extractor version '.FreeTextFactExtractor::VERSION, $display);
        self::assertStringContainsString('Allocations with a filled free text 2', $display);
        self::assertStringContainsString('… with at least one call sign 1 (50.0 %)', $display);
        self::assertStringContainsString('… with a regional code 1 (100.0 %)', $display);
        self::assertStringContainsString('Distinct regional codes 1', $display);
        self::assertStringContainsString('full 1', $display);
        self::assertStringContainsString('rtw 1', $display);
        self::assertStringContainsString('Allocations with at least one pathogen 1 (50.0 %)', $display);
        self::assertStringContainsString('Allocations with a possible unknown pathogen 1 (50.0 %)', $display);
        self::assertStringContainsString('mrsa 1', $display);
        self::assertStringNotContainsString('Fantasiekeim', $display);
        self::assertStringContainsString('Nothing was written. Run with --apply', $display);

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
        $tester = $this->tester($reader);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('… with at least one call sign 0 ', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * One pending allocation 'MTK 3-83-1, 3-82-1' in the store; the fake registry counts two new rows.
     * Expected: 1 allocation extracted, 2 links written with the current version, and the success line names 1
     * allocation and 2 new spellings; no call sign or code in the output.
     */
    public function testApplyWritesAndReportsCounts(): void
    {
        $store = new class implements FreeTextBackfillStoreInterface {
            /** @var list<array{allocation_id: int, vehicle_id: int, position: int, written_prefix: string|null}> */
            public array $links = [];
            public ?int $version = null;

            #[\Override]
            public function pendingBatch(int $afterId, int $limit, int $version): array
            {
                return 0 === $afterId ? [['id' => 5, 'notes' => 'MTK 3-83-1, 3-82-1', 'dispatch_area_id' => 1]] : [];
            }

            #[\Override]
            public function replaceFacts(array $allocations, array $links, int $version): void
            {
                $this->links = [...$this->links, ...$links];
                $this->version = [] === $allocations ? $this->version : $version;
            }
        };
        $registry = new class implements VehicleRegistryInterface {
            /** @var array<string, int> */
            private array $ids = [];

            #[\Override]
            public function reset(): void
            {
                $this->ids = [];
            }

            #[\Override]
            public function idFor(VehicleKey $key): int
            {
                return $this->ids[$key->cacheKey()] ??= \count($this->ids) + 1;
            }

            #[\Override]
            public function createdCount(): int
            {
                return \count($this->ids);
            }
        };
        $reader = new class implements FreeTextNotesReaderInterface {
            #[\Override]
            public function filledNotes(): iterable
            {
                return [];
            }
        };
        $tester = new CommandTester(new ExtractFreeTextCommand(
            new FreeTextExtractionPreview($reader, new FreeTextFactExtractor()),
            new FreeTextExtractionBackfill($store, $registry, new FreeTextFactExtractor()),
        ));

        self::assertSame(Command::SUCCESS, $tester->execute(['--apply' => true]));

        self::assertSame(
            [
                ['allocation_id' => 5, 'vehicle_id' => 1, 'position' => 0, 'written_prefix' => null],
                ['allocation_id' => 5, 'vehicle_id' => 2, 'position' => 1, 'written_prefix' => null],
            ],
            $store->links,
        );
        self::assertSame(FreeTextFactExtractor::VERSION, $store->version);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Allocations extracted 1', $display);
        self::assertStringContainsString('Stored the free-text facts of 1 allocations; 2 new vehicle spellings.', $display);
        self::assertStringNotContainsString('MTK', $display);
        self::assertStringNotContainsString('3-83-1', $display);
    }

    private function tester(FreeTextNotesReaderInterface $reader): CommandTester
    {
        $unused = new class implements FreeTextBackfillStoreInterface {
            #[\Override]
            public function pendingBatch(int $afterId, int $limit, int $version): array
            {
                throw new \LogicException('The dry run must not read pending allocations.');
            }

            #[\Override]
            public function replaceFacts(array $allocations, array $links, int $version): void
            {
                throw new \LogicException('The dry run must not write.');
            }
        };
        $registry = $this->createStub(VehicleRegistryInterface::class);

        return new CommandTester(new ExtractFreeTextCommand(
            new FreeTextExtractionPreview($reader, new FreeTextFactExtractor()),
            new FreeTextExtractionBackfill($unused, $registry, new FreeTextFactExtractor()),
        ));
    }
}
