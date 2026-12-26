<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\HospitalDataRemoval;

use App\Allocation\Application\HospitalDataRemoval\RemoveHospitalDataMessage;
use App\Allocation\Infrastructure\HospitalDataRemoval\RemoveHospitalDataMessageHandler;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A failed step of a hospital data removal (#2693): only the step is marked; the run, the audit entry and the
 * finished event wait until no retry follows. A retry runs the failed step again and skips the completed ones.
 */
final class RemoveHospitalDataMessageHandlerTest extends TestCase
{
    use HospitalDataRemovalRunFakes;

    public function testAFailedStepIsMarkedAndTheRunStaysOpen(): void
    {
        $this->pendingHospital();
        $this->runSteps = ['encounters' => ['status' => 'pending'], 'imports' => ['status' => 'pending'], 'kpi' => ['status' => 'pending']];
        $handler = $this->handler([
            $this->participant('encounters', static fn (): array => ['encounters' => 2]),
            $this->participant('imports', static fn (): array => throw new \RuntimeException('Disk full.')),
            $this->participant('kpi', static fn (): array => throw new \LogicException('The step after the failed one must not run.')),
        ]);

        try {
            $handler(new RemoveHospitalDataMessage(3, 7, 42));
            self::fail('The failure must reach Messenger.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Disk full.', $exception->getMessage());
        }

        self::assertSame([
            'encounters' => ['status' => 'completed', 'counts' => ['encounters' => 2]],
            'imports' => ['status' => 'failed'],
            'kpi' => ['status' => 'pending'],
        ], $this->runSteps);
        self::assertSame('running', $this->runStatus);
        self::assertSame([], $this->auditEntries);
        self::assertSame([], $this->finishedEvents);
        self::assertTrue($this->hospital->isDataRemovalPending());
    }

    public function testARetryRunsTheFailedStepAgainAndFinishesTheRun(): void
    {
        $this->pendingHospital();
        $this->runSteps = ['encounters' => ['status' => 'completed', 'counts' => ['encounters' => 2]], 'imports' => ['status' => 'failed']];
        $handler = $this->handler([
            $this->participant('encounters', static fn (): array => throw new \LogicException('A completed step must not run again.')),
            $this->participant('imports', static fn (): array => ['imports' => 1]),
        ]);

        $handler(new RemoveHospitalDataMessage(3, 7, 42));

        self::assertSame([
            'encounters' => ['status' => 'completed', 'counts' => ['encounters' => 2]],
            'imports' => ['status' => 'completed', 'counts' => ['imports' => 1]],
        ], $this->runSteps);
        self::assertSame('completed', $this->runStatus);
        self::assertCount(1, $this->auditEntries);
        self::assertSame(
            ['routine_version' => 3, 'outcome' => 'success', 'steps' => ['encounters' => ['encounters' => 2], 'imports' => ['imports' => 1]]],
            self::intentMetadata($this->auditEntries[0]),
        );
        self::assertCount(1, $this->finishedEvents);
        self::assertTrue($this->finishedEvents[0]->succeeded);
        self::assertFalse($this->hospital->isDataRemovalPending());
    }

    /**
     * @param list<HospitalDataRemovalParticipantInterface> $participants
     */
    private function handler(array $participants): RemoveHospitalDataMessageHandler
    {
        $entityManager = $this->entityManager();
        $progress = $this->progress();

        return new RemoveHospitalDataMessageHandler($entityManager, $progress, $this->outcome($entityManager, $progress), $participants);
    }

    /**
     * @param \Closure(): array<string, int> $remove
     */
    private function participant(string $key, \Closure $remove): HospitalDataRemovalParticipantInterface
    {
        return new readonly class($key, $remove) implements HospitalDataRemovalParticipantInterface {
            /**
             * @param \Closure(): array<string, int> $remove
             */
            public function __construct(
                private string $key,
                private \Closure $remove,
            ) {
            }

            public function key(): string
            {
                return $this->key;
            }

            public function label(): TranslatableInterface
            {
                return new TranslatableMessage($this->key);
            }

            public function countForHospital(int $hospitalId): array
            {
                return [];
            }

            public function removeForHospital(int $hospitalId): array
            {
                return ($this->remove)();
            }
        };
    }
}
