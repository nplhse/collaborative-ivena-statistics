<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Application\Service\ImportFileSharing;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Import\ObservedLockStore;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;

/**
 * Imports with the same file content share one stored file (#2648): reuse when an import is processed and deletion of the last user.
 */
final class ImportFileSharingTest extends DatabaseKernelTestCase
{
    private const string CHECKSUM = 'aaaa1111';

    /** @var list<string> */
    private array $writtenFiles = [];

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        $admin = UserFactory::createOne(['username' => 'sharing-admin']);
        $state = StateFactory::createOne(['createdBy' => $admin]);
        $area = DispatchAreaFactory::createOne(['state' => $state, 'createdBy' => $admin]);
        $this->hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $area, 'createdBy' => $admin]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenFiles);
        parent::tearDown();
    }

    public function testTheLaterImportUsesTheFileOfTheOlderOneAndItsOwnFileIsDeletedWhileTheLockIsHeld(): void
    {
        $first = $this->file();
        $this->import(ImportType::ALLOCATION, $first);
        $second = $this->file();
        $import = $this->import(ImportType::ALLOCATION, $second);
        $states = $this->observeLock($second);

        $this->sharing()->useFileOfOlderImport($import);

        self::assertSame($first, $import->getFilePath());
        self::assertTrue($this->storage()->exists($first));
        self::assertEquals([
            ['uses' => 1, 'file exists' => true],
            ['uses' => 0, 'file exists' => false],
        ], $states->getArrayCopy());
    }

    public function testTheOlderImportKeepsItsFileWhenItIsProcessedLast(): void
    {
        $first = $this->file();
        $import = $this->import(ImportType::ALLOCATION, $first);
        $second = $this->file();
        $this->import(ImportType::ALLOCATION, $second);

        $this->sharing()->useFileOfOlderImport($import);

        self::assertSame($first, $import->getFilePath());
        self::assertTrue($this->storage()->exists($first));
        self::assertTrue($this->storage()->exists($second));
    }

    public function testAReplacedFileStaysWhileAnotherImportUsesIt(): void
    {
        $this->import(ImportType::ALLOCATION, $this->file());
        $second = $this->file();
        $import = $this->import(ImportType::ALLOCATION, $second);
        $this->import(ImportType::ALLOCATION, $second);

        $this->sharing()->useFileOfOlderImport($import);

        self::assertNotSame($second, $import->getFilePath());
        self::assertTrue($this->storage()->exists($second));
    }

    /**
     * @return iterable<string, array{ImportType, ImportType, string, bool, bool}>
     */
    public static function importsThatKeepTheirFile(): iterable
    {
        yield 'other content' => [ImportType::ALLOCATION, ImportType::ALLOCATION, 'bbbb2222', true, false];
        yield 'other type' => [ImportType::CLOSURE, ImportType::ALLOCATION, self::CHECKSUM, true, false];
        yield 'encounter import' => [ImportType::ENCOUNTER, ImportType::ENCOUNTER, self::CHECKSUM, true, false];
        yield 'older file gone' => [ImportType::ALLOCATION, ImportType::ALLOCATION, self::CHECKSUM, false, false];
        yield 'raw data removed' => [ImportType::ALLOCATION, ImportType::ALLOCATION, self::CHECKSUM, true, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('importsThatKeepTheirFile')]
    public function testAnImportKeepsItsOwnFileWithoutAnOlderFileToShare(ImportType $type, ImportType $olderType, string $olderChecksum, bool $olderFileExists, bool $rawDataRemoved): void
    {
        $olderFile = $this->file();
        $older = $this->import($olderType, $olderFile)->setFileChecksum($olderChecksum);
        if ($rawDataRemoved) {
            $older->markRawDataRemoved(new \DateTimeImmutable('2026-12-01'), []);
        }
        self::getContainer()->get('doctrine.orm.entity_manager')->flush();
        if (!$olderFileExists) {
            new Filesystem()->remove($this->storage()->resolve($olderFile));
        }
        $own = $this->file();
        $import = $this->import($type, $own);

        $this->sharing()->useFileOfOlderImport($import);

        self::assertSame($own, $import->getFilePath());
        self::assertTrue($this->storage()->exists($own));
    }

    public function testDeletingAnImportKeepsTheFileUntilTheLastImportThatUsesItGoes(): void
    {
        $stored = $this->file();
        $first = $this->import(ImportType::ALLOCATION, $stored);
        $second = $this->import(ImportType::ALLOCATION, $stored);
        self::assertSame([$second->getId()], array_map(static fn (Import $other): ?int => $other->getId(), $this->sharing()->otherImports($first)));

        $deletion = self::getContainer()->get(ImportDeletionService::class);
        $deletion->delete($first);
        self::assertTrue($this->storage()->exists($stored), 'the second import still uses the file');
        self::assertSame([], $this->sharing()->otherImports($second));

        $deletion->delete($second);
        self::assertFalse($this->storage()->exists($stored), 'the last import takes the file with it');
    }

    public function testAnImportAndItsFileAreDeletedWhileTheLockIsHeld(): void
    {
        $stored = $this->file();
        $import = $this->import(ImportType::ALLOCATION, $stored);
        $states = $this->observeLock($stored);

        self::getContainer()->get(ImportDeletionService::class)->delete($import);

        self::assertEquals([
            ['uses' => 1, 'file exists' => true],
            ['uses' => 0, 'file exists' => false],
        ], $states->getArrayCopy());
    }

    public function testAnImportWithoutAStoredFileSharesNothing(): void
    {
        $import = $this->import(ImportType::ALLOCATION, '');

        self::assertSame([], $this->sharing()->otherImports($import));
        self::assertFalse($this->sharing()->isUsedByOthers('', (int) $import->getId()));
    }

    /**
     * Records how many imports use the file and whether it exists when the lock is taken and before it is released.
     *
     * @return \ArrayObject<int, array{uses: int, 'file exists': bool}>
     */
    private function observeLock(string $file): \ArrayObject
    {
        $imports = self::getContainer()->get(ImportRepository::class);
        $storage = $this->storage();
        $states = new \ArrayObject();
        $store = new ObservedLockStore(static function () use ($states, $imports, $storage, $file): void {
            $states->append(['uses' => $imports->count(['filePath' => $file]), 'file exists' => $storage->exists($file)]);
        });
        self::getContainer()->set(ImportFileSharing::class, new ImportFileSharing($imports, $storage, new LockFactory($store)));

        return $states;
    }

    private function import(ImportType $type, string $filePath): Import
    {
        return ImportFactory::createOne([
            'hospital' => $this->hospital,
            'type' => $type,
            'filePath' => $filePath,
            'fileChecksum' => self::CHECKSUM,
            'createdBy' => $this->hospital->getCreatedBy(),
        ]);
    }

    private function file(): string
    {
        $container = self::getContainer();
        $absolutePath = Path::join((string) $container->getParameter('app.imports_base_dir'), '_tests', getenv('TEST_TOKEN') ?: '0', bin2hex(random_bytes(6)).'.csv');
        new Filesystem()->dumpFile($absolutePath, "a;b\n1;2\n");
        $this->writtenFiles[] = $absolutePath;

        return ltrim(Path::makeRelative($absolutePath, (string) $container->getParameter('kernel.project_dir')), '/');
    }

    private function sharing(): ImportFileSharing
    {
        return self::getContainer()->get(ImportFileSharing::class);
    }

    private function storage(): ImportFileStorage
    {
        return self::getContainer()->get(ImportFileStorage::class);
    }
}
