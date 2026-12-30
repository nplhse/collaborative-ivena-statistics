<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Command;

use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogChecksum;
use App\Allocation\Application\ReferenceCatalog\Restore\CatalogMaintenanceGuard;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Shared\Infrastructure\Monitoring\Messenger\MessengerQueueAccess;
use App\Tests\Support\ReferenceCatalog\ReferenceCatalogPackageData as Data;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ImportReferenceCatalogCommandTest extends KernelTestCase
{
    private string $file;

    #[\Override]
    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/reference-catalog-import-'.bin2hex(random_bytes(6)).'.json';
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }

        parent::tearDown();
    }

    public function testImportsThePackageAndSaysItIsNotARestore(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $this->flat($tester->getDisplay());
        self::assertStringContainsString('It is not a restore', $display);
        self::assertStringContainsString('Imported 22 row(s)', $display);
        self::assertSame(1, $this->em()->getRepository(Hospital::class)->count([]));

        self::assertSame(Command::SUCCESS, $tester->execute(['--source' => $this->file, '--apply' => true]));
        self::assertStringContainsString('Nothing to do', $this->flat($tester->getDisplay()));
        self::assertSame(1, $this->em()->getRepository(Hospital::class)->count([]));
    }

    public function testDryRunWritesNothing(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('22 row(s) would be created', $this->flat($tester->getDisplay()));
        self::assertSame(0, $this->em()->getRepository(State::class)->count([]));
    }

    public function testConflictsStopTheImportBeforeAnyWrite(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        StateFactory::createOne(['name' => 'Hessen']);
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--apply' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        $display = $this->flat($tester->getDisplay());
        self::assertStringContainsString('conflicts with the database', $display);
        self::assertStringContainsString('states[0]', $display);
        self::assertSame(1, $this->em()->getRepository(State::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(Hospital::class)->count([]));
    }

    public function testAnInvalidPackageIsNotImported(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        $data = Data::complete();
        $data['meta']['version'] = 99;
        file_put_contents($this->file, json_encode($data, \JSON_THROW_ON_ERROR));

        $exitCode = $tester->execute(['--source' => $this->file, '--apply' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('not a valid reference catalog package', $this->flat($tester->getDisplay()));
        self::assertSame(0, $this->em()->getRepository(State::class)->count([]));
    }

    public function testReadsCatalogJsonInTheReferenceDirectoryByDefault(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        $this->file = $this->defaultPackagePath();
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Source:'.$this->file.'|', (string) preg_replace('/\s+/', '', $tester->getDisplay()));
        self::assertSame(0, $this->em()->getRepository(Hospital::class)->count([]));
    }

    public function testAnUnknownUserFails(): void
    {
        $tester = $this->tester();
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--user' => '999999', '--apply' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('No user found with ID 999999.', $this->flat($tester->getDisplay()));
    }

    public function testAUserValueThatIsNoIdIsRejected(): void
    {
        $tester = $this->tester();
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--user' => 'admin']);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('--user expects the ID of a user, not "admin".', $this->flat($tester->getDisplay()));
    }

    public function testReplaceDryRunShowsTheChangesAndWritesNothing(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        StateFactory::createOne(['name' => 'Saarland']);
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--mode' => 'replace']);

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $this->flat($tester->getDisplay());
        self::assertStringContainsString('state 1 2', $display);
        self::assertStringContainsString('no blockers', $display);
        self::assertSame(1, $this->em()->getRepository(State::class)->count([]));
    }

    public function testReplaceRestoresTheCatalog(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        StateFactory::createOne(['name' => 'Saarland']);
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--mode' => 'replace', '--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Restored the catalog', $this->flat($tester->getDisplay()));
        self::assertSame(2, $this->em()->getRepository(State::class)->count([]));
        self::assertNull($this->em()->getRepository(State::class)->findOneBy(['name' => 'Saarland']));
    }

    public function testReplaceListsBlockersAndChangesNothing(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        HospitalFactory::createOne();
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--mode' => 'replace', '--apply' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        $display = $this->flat($tester->getDisplay());
        self::assertStringContainsString('Restore blocked', $display);
        self::assertStringContainsString('permissions (hospital owner)', $display);
        self::assertSame(1, $this->em()->getRepository(Hospital::class)->count([]));
    }

    public function testReplaceNeedsACompletePackage(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        $full = Data::complete();
        $this->writePackage(Data::withCounts(['meta' => ['types' => ['state'], 'complete' => false] + $full['meta'], 'states' => $full['states']]));

        $exitCode = $tester->execute(['--source' => $this->file, '--mode' => 'replace', '--apply' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('needs a complete package', $this->flat($tester->getDisplay()));
    }

    public function testReplaceRefusesWhileMessagesAreWaiting(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        $this->writePackage(Data::complete());
        $this->em()->getConnection()->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('{}', '{}', 'high', NOW(), NOW())");

        $exitCode = $tester->execute(['--source' => $this->file, '--mode' => 'replace', '--apply' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Stop the workers', $this->flat($tester->getDisplay()));
        self::assertSame(0, $this->em()->getRepository(State::class)->count([]));
    }

    public function testReplaceRefusesWhenTheQueuesCannotBeRead(): void
    {
        self::bootKernel();
        self::getContainer()->set(MessengerQueueAccess::class, new MessengerQueueAccess('redis://localhost'));
        $tester = new CommandTester(new Application(self::$kernel)->find('app:reference:import'));
        UserFactory::new()->asAdmin()->create();
        $this->writePackage(Data::complete());

        $exitCode = $tester->execute(['--source' => $this->file, '--mode' => 'replace', '--apply' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('waiting work cannot be seen', $this->flat($tester->getDisplay()));
        self::assertSame(0, $this->em()->getRepository(State::class)->count([]));
    }

    public function testReplaceRefusesWhileAnotherMaintenanceRuns(): void
    {
        $tester = $this->tester();
        UserFactory::new()->asAdmin()->create();
        $this->writePackage(Data::complete());
        /** @var CatalogMaintenanceGuard $guard */
        $guard = self::getContainer()->get(CatalogMaintenanceGuard::class);
        $lock = $guard->acquire();
        self::assertNotNull($lock);

        try {
            $exitCode = $tester->execute(['--source' => $this->file, '--mode' => 'replace', '--apply' => true]);
        } finally {
            $lock->release();
        }

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Another restore or development reset is running', $this->flat($tester->getDisplay()));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writePackage(array $data): void
    {
        /** @var DenormalizerInterface $denormalizer */
        $denormalizer = self::getContainer()->get(DenormalizerInterface::class);
        /** @var ReferenceCatalogChecksum $checksum */
        $checksum = self::getContainer()->get(ReferenceCatalogChecksum::class);

        file_put_contents($this->file, json_encode(Data::withChecksum($data, $denormalizer, $checksum), \JSON_THROW_ON_ERROR));
    }

    private function flat(string $display): string
    {
        return (string) preg_replace('/\s+/', ' ', $display);
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return $em;
    }

    /**
     * The default package path (#2267): catalog.json in app.backup.reference_dir.
     */
    private function defaultPackagePath(): string
    {
        $referenceDir = self::getContainer()->getParameter('app.backup.reference_dir');
        self::assertIsString($referenceDir);
        if (!is_dir($referenceDir)) {
            mkdir($referenceDir, 0o777, true);
        }

        return $referenceDir.'/catalog.json';
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('app:reference:import'));
    }
}
