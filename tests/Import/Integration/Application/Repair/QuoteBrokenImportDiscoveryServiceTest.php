<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Repair;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Repair\ImportSourceFileGate;
use App\Import\Application\Repair\QuoteBrokenImportCandidate;
use App\Import\Application\Repair\QuoteBrokenImportDiscoveryResult;
use App\Import\Application\Repair\QuoteBrokenImportDiscoveryService;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportSourceFileStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Source files live under a temporary project directory; a stored path "var/imports/<name>" resolves into it.
 */
final class QuoteBrokenImportDiscoveryServiceTest extends DatabaseKernelTestCase
{
    /** A reject row that matches the PZC pattern of the discovery query (PZC starting with 332). */
    private const array QUOTE_BROKEN_ROW = ['pzc' => '33201'];

    private string $projectDir;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        self::bootKernel();
        UserFactory::createOne();
        $this->projectDir = sys_get_temp_dir().'/import-discovery-'.bin2hex(random_bytes(4));
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir(Path::join($this->projectDir, 'var', 'imports'), 0775);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectDir);

        parent::tearDown();
    }

    public function testCountsTheQuoteBrokenRejectsOfAnImportWithAReadySourceFile(): void
    {
        $this->filesystem->dumpFile(Path::join($this->projectDir, 'var/imports/ready.csv'), "header\n");
        $import = $this->import('var/imports/ready.csv', name: 'March export', hospitalName: 'Klinikum Test');
        $this->reject($import, self::QUOTE_BROKEN_ROW);
        $this->reject($import, ['pzc_und_text' => '', 'manv' => 'Leitstelle Testkreis']);
        $this->reject($import, ['pzc' => '123'], ['createdAt: not a valid datetime', 'mciId should not be blank']);
        $this->reject($import, ['pzc' => '123'], ['age: not a number']);

        $result = $this->service()->discover();

        self::assertSame([], $result->skipped);
        self::assertCount(1, $result->ready);
        $candidate = $result->ready[0];
        self::assertSame($import->getId(), $candidate->importId);
        self::assertSame('March export', $candidate->importName);
        self::assertSame('Klinikum Test', $candidate->hospitalName);
        self::assertSame('var/imports/ready.csv', $candidate->filePath);
        self::assertSame(3, $candidate->rejectCount, 'Three of the four rejects match one of the quote-broken patterns.');
        self::assertSame(ImportSourceFileStatus::Ready, $candidate->sourceStatus);
    }

    public function testWithoutSinceImportsOfAnyAgeAreFound(): void
    {
        $import = $this->import('var/imports/missing.csv', createdAt: '2020-01-01 10:00:00');
        $this->reject($import, self::QUOTE_BROKEN_ROW);

        $result = $this->service()->discover(null, null);

        self::assertSame([$import->getId()], $this->importIds($result));
    }

    public function testSinceLeavesOutImportsCreatedBefore(): void
    {
        $older = $this->import('var/imports/older.csv', createdAt: '2025-04-30 23:59:59');
        $newer = $this->import('var/imports/newer.csv', createdAt: '2025-05-01 00:00:00');
        $this->reject($older, self::QUOTE_BROKEN_ROW);
        $this->reject($newer, self::QUOTE_BROKEN_ROW);

        $result = $this->service()->discover(new \DateTimeImmutable('2025-05-01 00:00:00'));

        self::assertSame([$newer->getId()], $this->importIds($result));
    }

    public function testDiscoverLimitsToOnlyImportId(): void
    {
        $other = $this->import('var/imports/other.csv');
        $wanted = $this->import('var/imports/wanted.csv');
        $this->reject($other, self::QUOTE_BROKEN_ROW);
        $this->reject($wanted, self::QUOTE_BROKEN_ROW);

        $result = $this->service()->discover(null, $wanted->getId());

        self::assertSame([$wanted->getId()], $this->importIds($result));
    }

    public function testAnImportWithoutAStoredFilePathIsSkipped(): void
    {
        $import = $this->import('');
        $this->reject($import, self::QUOTE_BROKEN_ROW);

        $result = $this->service()->discover();

        self::assertSame([], $result->ready);
        self::assertCount(1, $result->skipped);
        self::assertSame('', $result->skipped[0]->filePath);
        self::assertSame(ImportSourceFileStatus::EmptyPath, $result->skipped[0]->sourceStatus);
    }

    private function service(): QuoteBrokenImportDiscoveryService
    {
        $gate = new ImportSourceFileGate(new ImportFileStorage(
            $this->projectDir,
            Path::join($this->projectDir, 'var', 'imports'),
            $this->filesystem,
            new NullLogger(),
        ));

        return new QuoteBrokenImportDiscoveryService(self::getContainer()->get(Connection::class), $gate, new NullLogger());
    }

    private function import(string $filePath, string $name = 'Export', string $hospitalName = 'Klinikum', string $createdAt = '2026-03-15 10:00:00'): Import
    {
        $state = StateFactory::createOne();

        return ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne([
                'name' => $hospitalName,
                'state' => $state,
                'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            ]),
            'filePath' => $filePath,
            'name' => $name,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }

    /**
     * @param array<string, string> $row
     * @param list<string>          $messages
     */
    private function reject(Import $import, array $row, array $messages = ['REF_NOT_FOUND | field=indication']): void
    {
        $reject = new ImportReject();
        $reject->setImport($import);
        $reject->setLineNumber(2);
        $reject->setMessages($messages);
        $reject->setRow($row);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($reject);
        $entityManager->flush();
    }

    /**
     * @return list<int>
     */
    private function importIds(QuoteBrokenImportDiscoveryResult $result): array
    {
        return array_map(static fn (QuoteBrokenImportCandidate $candidate): int => $candidate->importId, [...$result->ready, ...$result->skipped]);
    }
}
