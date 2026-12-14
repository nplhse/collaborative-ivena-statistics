<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\EventSubscriber;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Service\ImportExportPeriodDeriver;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\EventSubscriber\ImportCompletedSubscriber;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\Application\Message\RebuildAllocationStatsProjection;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(ImportCompletedSubscriber::class)]
final class ImportCompletedSubscriberTest extends DatabaseKernelTestCase
{
    /** @var list<object> */
    private array $dispatchedMessages = [];

    /** @var list<array{int|null, \DateTimeImmutable|null, \DateTimeImmutable|null}> */
    private array $analysisRequests = [];

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testDispatchesProjectionRebuildForCompletedAllocationImport(): void
    {
        $import = $this->createImport(ImportType::ALLOCATION);

        $this->subscriber()->onImportCompleted(new ImportCompleted((int) $import->getId()));

        self::assertCount(1, $this->dispatchedMessages);
        self::assertInstanceOf(RebuildAllocationStatsProjection::class, $this->dispatchedMessages[0]);
        self::assertSame($import->getId(), $this->dispatchedMessages[0]->importId);
    }

    public function testRequestsAnalysisOverTheExportPeriodForClosureImport(): void
    {
        $import = $this->createImport(ImportType::CLOSURE);
        $import->applyDerivedExportPeriod(new \DateTimeImmutable('2026-03-01 00:00:00'), new \DateTimeImmutable('2026-04-01 00:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->subscriber()->onImportCompleted(new ImportCompleted((int) $import->getId()));

        self::assertCount(1, $this->analysisRequests);
        [$hospitalId, $from, $to] = $this->analysisRequests[0];
        self::assertSame($import->getHospital()?->getId(), $hospitalId);
        self::assertSame('2026-03-01 00:00', $from?->format('Y-m-d H:i'));
        self::assertSame('2026-04-01 00:00', $to?->format('Y-m-d H:i'));
        self::assertSame([], $this->dispatchedMessages);
    }

    private function subscriber(): ImportCompletedSubscriber
    {
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatchedMessages[] = $message;

            return new Envelope($message);
        });
        $closureRebuild = $this->createStub(ClosureRebuildRequestInterface::class);
        $closureRebuild->method('requestAnalysis')->willReturnCallback(function (?int $hospitalId, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): bool {
            $this->analysisRequests[] = [$hospitalId, $from, $to];

            return true;
        });

        return new ImportCompletedSubscriber(
            $messageBus,
            self::getContainer()->get(EntityManagerInterface::class),
            $closureRebuild,
            self::getContainer()->get(ImportExportPeriodDeriver::class),
        );
    }

    private function createImport(ImportType $type): Import
    {
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]);

        return ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => UserFactory::createOne(),
            'type' => $type,
            'status' => ImportStatus::COMPLETED,
        ]);
    }
}
