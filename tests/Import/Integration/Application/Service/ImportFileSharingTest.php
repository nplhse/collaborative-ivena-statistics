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
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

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

    public function testAnUploadWithTheContentOfAStoredFileUsesThatFileAndIsDeleted(): void
    {
        $stored = $this->file();
        $this->import(ImportType::ALLOCATION, $stored);
        $upload = $this->file();

        $path = $this->sharing()->storedPathFor(ImportType::ALLOCATION, $upload, self::CHECKSUM);

        self::assertSame($stored, $path);
        self::assertFalse($this->storage()->exists($upload), 'the redundant upload is deleted');
        self::assertTrue($this->storage()->exists($stored));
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
        $upload = $this->file();

        self::assertSame($upload, $this->sharing()->storedPathFor($uploadType, $upload, $checksum));
        self::assertTrue($this->storage()->exists($upload));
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

    public function testAnImportWithoutAStoredFileSharesNothing(): void
    {
        $import = $this->import(ImportType::ALLOCATION, '');

        self::assertSame([], $this->sharing()->otherImports($import));
        self::assertFalse($this->sharing()->isUsedByOthers('', (int) $import->getId()));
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
