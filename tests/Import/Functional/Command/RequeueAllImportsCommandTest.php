<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\ImportDispatchExitCode;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportBatchRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\UI\Console\Command\RequeueAllImportsCommand;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class RequeueAllImportsCommandTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testWithoutApplyNothingIsDispatchedAndNoCheckpointsAreWritten(): void
    {
        $seed = $this->seedReferenceGraph();
        ImportFactory::createMany(2, ['hospital' => $seed['hospital'], 'createdBy' => $seed['user'], 'type' => ImportType::ALLOCATION]);

        $tester = $this->commandTester();
        $exitCode = $tester->execute([]);

        self::assertSame(ImportDispatchExitCode::SUCCESS, $exitCode);
        self::assertStringContainsString('would_dispatch', $tester->getDisplay());
        self::assertSame(0, $this->countBatchRuns());
    }

    public function testBatchItemsReferenceTheirRunAndNotifyUserIsTheInitiator(): void
    {
        $seed = $this->seedReferenceGraph();
        $admin = UserFactory::createOne(['username' => 'requeue-admin']);
        $target = ImportFactory::createOne(['hospital' => $seed['hospital'], 'createdBy' => $seed['user'], 'type' => ImportType::ALLOCATION, 'name' => 'Run Import']);

        $tester = $this->commandTester();
        $exitCode = $tester->execute([
            '--import' => [(string) $target->getId()],
            '--notify-user' => (string) $admin->getId(),
            '--apply' => true,
        ]);

        self::assertSame(ImportDispatchExitCode::SUCCESS, $exitCode);
        $this->em->clear();
        $items = $this->em->getRepository(ImportBatchRunItem::class)->findBy(['importId' => $target->getId()]);
        self::assertCount(1, $items);
        $run = $items[0]->getImportRun();
        self::assertNotNull($run, 'The batch item references the run registered for it.');
        self::assertSame($admin->getId(), $run->getInitiatedBy()?->getId());
        self::assertSame(ImportRunTrigger::BatchRequeue, $run->getTrigger());
        self::assertSame($target->getId(), $run->getImport()->getId());
    }

    public function testUnknownNotifyUserIsRejected(): void
    {
        $tester = $this->commandTester();
        $exitCode = $tester->execute(['--notify-user' => 'requeue-admin', '--apply' => true]);

        self::assertSame(ImportDispatchExitCode::CRITICAL, $exitCode);
        self::assertStringContainsString('--notify-user expects the ID of a user', $tester->getDisplay());
        self::assertSame(0, $this->countBatchRuns());
    }

    public function testImportOptionProcessesListedImports(): void
    {
        $seed = $this->seedReferenceGraph();
        ImportFactory::createOne(['hospital' => $seed['hospital'], 'createdBy' => $seed['user'], 'type' => ImportType::ALLOCATION, 'name' => 'Skip Import']);
        $first = ImportFactory::createOne(['hospital' => $seed['hospital'], 'createdBy' => $seed['user'], 'type' => ImportType::ALLOCATION, 'name' => 'Keep Import A']);
        $second = ImportFactory::createOne(['hospital' => $seed['hospital'], 'createdBy' => $seed['user'], 'type' => ImportType::ALLOCATION, 'name' => 'Keep Import B']);

        $tester = $this->commandTester();
        $exitCode = $tester->execute([
            '--import' => [(string) $first->getId(), (string) $second->getId()],
            '--apply' => true,
        ]);

        self::assertSame(ImportDispatchExitCode::SUCCESS, $exitCode);
        self::assertSame(2, $this->countBatchRunItems());
        self::assertStringContainsString('Keep Import A', $tester->getDisplay());
        self::assertStringContainsString('Keep Import B', $tester->getDisplay());
        self::assertStringNotContainsString('Skip Import', $tester->getDisplay());
    }

    public function testHandleSignalBeforeRunDoesNotFail(): void
    {
        $command = self::getContainer()->get(RequeueAllImportsCommand::class);
        self::assertInstanceOf(RequeueAllImportsCommand::class, $command);

        self::assertFalse($command->handleSignal(\SIGINT));
        self::assertFalse($command->handleSignal(\SIGTERM));
    }

    public function testExhaustedRetriesAreReportedWithCriticalExit(): void
    {
        $seed = $this->seedReferenceGraph();
        $import = ImportFactory::createOne(['hospital' => $seed['hospital'], 'createdBy' => $seed['user'], 'type' => ImportType::ALLOCATION]);

        $run = new ImportBatchRun([]);
        $item = new ImportBatchRunItem($import->getId(), 'Failed Import');
        $item->markRunning();
        $item->markDispatchFailed('error');
        $item->markRunning();
        $item->markDispatchFailed('error');
        $item->markRunning();
        $item->markDispatchFailed('error');
        $run->addItem($item);
        $run->setStatus(ImportBatchRunStatus::Failed);
        $this->em->persist($run);
        $this->em->flush();

        $tester = $this->commandTester();
        $exitCode = $tester->execute([
            '--resume' => true,
            '--max-retries-per-import' => '3',
            '--apply' => true,
        ]);

        self::assertSame(ImportDispatchExitCode::CRITICAL, $exitCode);
        self::assertStringContainsString('Max retries exceeded', $tester->getDisplay());
    }

    public function testAnImportValueThatIsNoIdIsRejected(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['--import' => ['8;9'], '--apply' => true]);

        self::assertSame(ImportDispatchExitCode::CRITICAL, $exitCode);
        self::assertStringContainsString('--import expects IDs of imports, not "8;9".', $tester->getDisplay());
        self::assertSame(0, $this->countBatchRuns());
    }

    /**
     * @return array{user: object, hospital: object}
     */
    private function seedReferenceGraph(): array
    {
        $user = UserFactory::createOne(['username' => 'requeue-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'RequeueState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'RequeueDispatchArea', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'RequeueHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
        ]);

        return [
            'user' => $user,
            'hospital' => $hospital,
        ];
    }

    private function commandTester(): CommandTester
    {
        $application = new Application(self::$kernel);
        $command = $application->find('app:import:requeue-all');

        return new CommandTester($command);
    }

    private function countBatchRuns(): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(ImportBatchRun::class, 'r')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function countBatchRunItems(): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(i.id)')
            ->from(ImportBatchRunItem::class, 'i')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
