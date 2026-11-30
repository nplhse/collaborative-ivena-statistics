<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\EventSubscriber;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\EventSubscriber\ImportCompletedActivitySubscriber;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\Contract\UserActivityRecorderInterface;
use App\User\Application\Contract\UserImportActivityProviderInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\UserActivityType;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Repository\UserActivityRepository;
use PHPUnit\Framework\Attributes\DataProvider;

use function Zenstruck\Foundry\Persistence\flush_after;

final class ImportCompletedActivitySubscriberTest extends DatabaseKernelTestCase
{
    public function testFirstSuccessfulImportWritesTheFirstImportActivity(): void
    {
        $user = UserFactory::createOne();
        $first = $this->import($user, HospitalFactory::createOne(), ImportStatus::COMPLETED, '2024-01-01 10:00:00');

        $this->subscriber()->onImportCompleted(new ImportCompleted((int) $first->getId()));

        self::assertSame([UserActivityType::FIRST_IMPORT], $this->activityTypes($user));
    }

    public function testTenthSuccessfulImportWritesAMilestoneAlsoWhenItIsPartial(): void
    {
        $user = UserFactory::createOne();
        $hospital = HospitalFactory::createOne(['name' => 'Milestone Klinik']);
        $this->earlierSuccessfulImports($user, $hospital, 9);
        $tenth = $this->import($user, $hospital, ImportStatus::PARTIAL, '2024-01-10 10:00:00');

        $this->subscriber()->onImportCompleted(new ImportCompleted((int) $tenth->getId()));

        self::assertSame([UserActivityType::IMPORT_MILESTONE], $this->activityTypes($user));
    }

    public function testImportBetweenMilestonesWritesNoActivity(): void
    {
        $user = UserFactory::createOne();
        $hospital = HospitalFactory::createOne(['name' => 'Milestone Klinik']);
        $this->earlierSuccessfulImports($user, $hospital, 10);
        $eleventh = $this->import($user, $hospital, ImportStatus::COMPLETED, '2024-01-12 10:00:00');

        $this->subscriber()->onImportCompleted(new ImportCompleted((int) $eleventh->getId()));

        self::assertSame([], $this->activityTypes($user));
    }

    #[DataProvider('unsuccessfulStatuses')]
    public function testUnsuccessfulImportWritesNoActivity(ImportStatus $status): void
    {
        $user = UserFactory::createOne();
        $import = $this->import($user, HospitalFactory::createOne(), $status, '2024-01-01 10:00:00');

        $this->subscriber()->onImportCompleted(new ImportCompleted((int) $import->getId()));

        self::assertSame([], $this->activityTypes($user));
    }

    /**
     * @return iterable<string, array{ImportStatus}>
     */
    public static function unsuccessfulStatuses(): iterable
    {
        yield 'failed' => [ImportStatus::FAILED];
        yield 'cancelled' => [ImportStatus::CANCELLED];
    }

    private function import(User $user, Hospital $hospital, ImportStatus $status, string $createdAt): Import
    {
        return ImportFactory::createOne([
            'createdBy' => $user,
            'hospital' => $hospital,
            'status' => $status,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }

    /**
     * Successful imports from 1 January 2024 on, one per day, without completion events.
     */
    private function earlierSuccessfulImports(User $user, Hospital $hospital, int $count): void
    {
        flush_after(static fn (): array => ImportFactory::createSequence(array_map(
            static fn (int $day): array => [
                'createdBy' => $user,
                'hospital' => $hospital,
                'status' => ImportStatus::COMPLETED,
                'createdAt' => new \DateTimeImmutable(\sprintf('2024-01-%02d 09:00:00', $day)),
            ],
            range(1, $count),
        )));
    }

    /**
     * @return list<UserActivityType>
     */
    private function activityTypes(User $user): array
    {
        return array_map(
            static fn ($activity): UserActivityType => $activity->getType(),
            self::getContainer()->get(UserActivityRepository::class)->findBy(['user' => $user], ['id' => 'ASC']),
        );
    }

    private function subscriber(): ImportCompletedActivitySubscriber
    {
        return new ImportCompletedActivitySubscriber(
            self::getContainer()->get(ImportRepository::class),
            self::getContainer()->get(UserImportActivityProviderInterface::class),
            self::getContainer()->get(UserActivityRecorderInterface::class),
        );
    }
}
