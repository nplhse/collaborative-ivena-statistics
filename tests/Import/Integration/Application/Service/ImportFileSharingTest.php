<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Exception\ImportSourceFileNotFoundException;
use App\Import\Application\Service\ImportCreator;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Application\Service\ImportFileSharing;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Import\ObservedLockStore;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;

/**
 * Imports with the same file content share one stored file (#2648): reuse on upload and deletion of the last user.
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

    public function testAnUploadWithTheContentOfAStoredFileUsesThatFileAndIsDeletedAfterTheImportIsSaved(): void
    {
        $stored = $this->file();
        $this->import(ImportType::ALLOCATION, $stored);
        $upload = $this->file();
        $states = $this->observeLock($upload);

        $import = $this->newImport($upload)->setName('Same file again');
        self::getContainer()->get(ImportCreator::class)->createFromUpload($import);

        self::assertSame($stored, $import->getFilePath());
        self::assertTrue($this->storage()->exists($stored));
        self::assertEquals([
            ['imports' => 1, 'file exists' => true],
            ['imports' => 2, 'file exists' => false],
        ], $states->getArrayCopy(), 'The import is saved and the upload is deleted while the lock is held.');
    }

    public function testAnUploadStaysWhenItsImportCannotBeSaved(): void
    {
        $this->import(ImportType::ALLOCATION, $this->file());
        $upload = $this->file();

        try {
            // An import needs a name.
            self::getContainer()->get(ImportCreator::class)->createFromUpload($this->newImport($upload));
            self::fail('The import must not be saved.');
        } catch (NotNullConstraintViolationException) {
        }

        self::assertTrue($this->storage()->exists($upload));
    }

    public function testAnImportFromAStoredFileThatIsGoneIsNotSaved(): void
    {
        $stored = $this->file();
        $source = $this->import(ImportType::ALLOCATION, $stored);
        new Filesystem()->remove($this->storage()->resolve($stored));

        try {
            self::getContainer()->get(ImportCreator::class)->createFromStoredFile($this->newImport($stored)->setName('Copy'), (int) $source->getId());
            self::fail('The import must not be saved.');
        } catch (ImportSourceFileNotFoundException) {
        }

        self::assertSame(1, self::getContainer()->get(ImportRepository::class)->count());
    }

    /**
     * @return iterable<string, array{ImportType, ImportType, string, bool, bool}>
     */
    public static function uploadsThatKeepTheirFile(): iterable
    {
        yield 'other content' => [ImportType::ALLOCATION, ImportType::ALLOCATION, 'bbbb2222', true, false];
        yield 'other type' => [ImportType::CLOSURE, ImportType::ALLOCATION, self::CHECKSUM, true, false];
        yield 'encounter upload' => [ImportType::ENCOUNTER, ImportType::ENCOUNTER, self::CHECKSUM, true, false];
        yield 'stored file gone' => [ImportType::ALLOCATION, ImportType::ALLOCATION, self::CHECKSUM, false, false];
        yield 'raw data removed' => [ImportType::ALLOCATION, ImportType::ALLOCATION, self::CHECKSUM, true, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uploadsThatKeepTheirFile')]
    public function testAnUploadKeepsItsOwnFileWithoutAStoredFileToShare(ImportType $uploadType, ImportType $storedType, string $checksum, bool $storedFileExists, bool $rawDataRemoved): void
    {
        $stored = $this->file();
        $import = $this->import($storedType, $stored);
        if ($rawDataRemoved) {
            $import->markRawDataRemoved(new \DateTimeImmutable('2026-12-01'), []);
            self::getContainer()->get('doctrine.orm.entity_manager')->flush();
        }
        if (!$storedFileExists) {
            new Filesystem()->remove($this->storage()->resolve($stored));
        }

        self::assertNull($this->sharing()->findStoredFile($uploadType, $checksum));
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
            ['imports' => 1, 'file exists' => true],
            ['imports' => 0, 'file exists' => false],
        ], $states->getArrayCopy());
    }

    public function testAnImportWithoutAStoredFileSharesNothing(): void
    {
        $import = $this->import(ImportType::ALLOCATION, '');

        self::assertSame([], $this->sharing()->otherImports($import));
        self::assertFalse($this->sharing()->isUsedByOthers('', (int) $import->getId()));
    }

    /**
     * Records the number of imports and whether the file exists when the lock is taken and before it is released.
     *
     * @return \ArrayObject<int, array{imports: int, 'file exists': bool}>
     */
    private function observeLock(string $file): \ArrayObject
    {
        $imports = self::getContainer()->get(ImportRepository::class);
        $storage = $this->storage();
        $states = new \ArrayObject();
        $store = new ObservedLockStore(static function () use ($states, $imports, $storage, $file): void {
            $states->append(['imports' => $imports->count(), 'file exists' => $storage->exists($file)]);
        });
        self::getContainer()->set(ImportFileSharing::class, new ImportFileSharing($imports, $storage, new LockFactory($store)));

        return $states;
    }

    private function newImport(string $filePath): Import
    {
        return new Import()
            ->setHospital($this->hospital)
            ->setCreatedBy($this->hospital->getCreatedBy())
            ->setType(ImportType::ALLOCATION)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath($filePath)
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize(8)
            ->setFileChecksum(self::CHECKSUM)
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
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
