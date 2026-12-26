<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Query;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Query\ImportDurationForecastQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

final class ImportDurationForecastQueryTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected function setUp(): void
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne(['createdBy' => $user]);
        $area = DispatchAreaFactory::createOne(['state' => $state, 'createdBy' => $user]);
        HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $area, 'createdBy' => $user]);
    }

    public function testOnlySuccessfulRunsOfTheSameTypeCount(): void
    {
        self::mockTime('2026-12-01 12:00:00');
        foreach ([60, 70, 80, 90] as $seconds) {
            $this->finishedRun(ImportType::ALLOCATION, ImportRunStatus::Completed, $seconds);
        }
        $this->finishedRun(ImportType::CLOSURE, ImportRunStatus::Completed, 5);
        $this->finishedRun(ImportType::ALLOCATION, ImportRunStatus::Failed, 5);
        $this->finishedRun(ImportType::ALLOCATION, ImportRunStatus::Superseded, 5);
        $import = $this->import(ImportType::ALLOCATION, ImportStatus::PENDING);

        self::assertNull($this->query()->forImport($import)?->expectedSeconds, 'Four runs are not enough.');

        $this->finishedRun(ImportType::ALLOCATION, ImportRunStatus::Partial, 100);
        self::assertSame(80, $this->query()->forImport($import)?->expectedSeconds);
    }

    /** An old import that is processed again has waited only since the new run was requested. */
    public function testTheWaitingTimeStartsWithTheCurrentRun(): void
    {
        self::mockTime('2026-12-01 12:00:00');
        $import = $this->import(ImportType::ALLOCATION, ImportStatus::PENDING);
        self::mockTime('2026-12-02 12:00:00');
        $run = $this->registerRun($import);
        $import->setCurrentRunId($run->getId());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::mockTime('2026-12-02 12:04:59');
        self::assertFalse($this->query()->forImport($import)->isLate());

        self::mockTime('2026-12-02 12:05:00');
        self::assertTrue($this->query()->forImport($import)->isLate());
    }

    public function testAFinishedImportHasNoForecast(): void
    {
        self::assertNull($this->query()->forImport($this->import(ImportType::ALLOCATION, ImportStatus::COMPLETED)));
    }

    private function query(): ImportDurationForecastQuery
    {
        return self::getContainer()->get(ImportDurationForecastQuery::class);
    }

    private function import(ImportType $type, ImportStatus $status): Import
    {
        return ImportFactory::createOne(['type' => $type, 'status' => $status, 'fileSize' => 1000]);
    }

    private function registerRun(Import $import): ImportRun
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $run = new ImportRun(Uuid::v7(), $import, ImportRunTrigger::Upload);
        $entityManager->persist($run);
        $entityManager->flush();

        return $run;
    }

    private function finishedRun(ImportType $type, ImportRunStatus $status, int $seconds): void
    {
        $run = $this->registerRun($this->import($type, ImportStatus::COMPLETED));
        $startedAt = new \DateTimeImmutable('2026-12-01 10:00:00');
        self::getContainer()->get(Connection::class)->update('import_run', [
            'status' => $status->value,
            'started_at' => $startedAt->format('Y-m-d H:i:s'),
            'finished_at' => $startedAt->modify(\sprintf('+%d seconds', $seconds))->format('Y-m-d H:i:s'),
        ], ['id' => $run->getId()->toRfc4122()]);
    }
}
