<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class DiscardFailedImportRowsCommandTest extends KernelTestCase
{
    use Factories;

    private Connection $connection;
    private Hospital $hospital;
    private User $user;

    /** @var list<string> directories a test wrote source files to */
    private array $writtenDirs = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);

        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $this->user = UserFactory::createOne(['username' => 'discard-failed-rows']);
        $this->hospital = HospitalFactory::createOne(['name' => 'Discard Hospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenDirs);
        $this->writtenDirs = [];

        parent::tearDown();
    }

    public function testDryRunReportsTheCandidatesAndTheImportsToReprocessAndChangesNothing(): void
    {
        $olderId = $this->completedImportWithRows(1);
        $this->connection->update('import', ['created_at' => '2025-01-01 00:00:00'], ['id' => $olderId]);
        $id = $this->failedImportWithRows(2);
        $this->connection->update('import', ['rows_deduplicated_replaced' => 1, 'created_at' => '2025-06-01 00:00:00'], ['id' => $id]);
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Dry run', $tester->getDisplay());
        self::assertStringContainsString('discard', $tester->getDisplay());
        self::assertStringContainsString('app:import:start '.$olderId, $tester->getDisplay());
        self::assertSame(2, $this->countAllocations($id));
    }

    public function testForceRemovesTheRowsOfFailedImports(): void
    {
        $id = $this->failedImportWithRows(2);
        $tester = $this->tester();

        $exitCode = $tester->execute(['--force' => true]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Removed the rows of 1 import(s).', $tester->getDisplay());
        self::assertSame(0, $this->countAllocations($id));
    }

    public function testReportsWhenNoFailedImportHoldsRows(): void
    {
        $this->completedImportWithRows(1);
        $tester = $this->tester();

        $exitCode = $tester->execute(['--force' => true]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('No failed import holds rows', $tester->getDisplay());
    }

    private function failedImportWithRows(int $rows): int
    {
        $import = ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::FAILED,
            'filePath' => $this->writeSourceFile(),
        ]);
        $this->createAllocations($import, $rows);

        return (int) $import->getId();
    }

    private function completedImportWithRows(int $rows): int
    {
        $import = ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
        ]);
        $this->createAllocations($import, $rows);

        return (int) $import->getId();
    }

    private function createAllocations(Import $import, int $rows): void
    {
        AllocationFactory::createMany($rows, [
            'import' => $import,
            'hospital' => $this->hospital,
            'assessment' => null,
            'infection' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'indicationNormalized' => null,
        ]);
    }

    private function writeSourceFile(): string
    {
        $base = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $dir = $base.'/_tests/discard-failed/'.bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0775, true));
        $this->writtenDirs[] = $dir;
        $path = $dir.'/source.csv';
        self::assertNotFalse(file_put_contents($path, "header\n"));

        return ltrim(substr($path, \strlen($projectDir)), '/');
    }

    private function countAllocations(int $importId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM allocation WHERE import_id = ?', [$importId]);
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel);

        return new CommandTester($application->find('app:import:discard-failed-rows'));
    }
}
