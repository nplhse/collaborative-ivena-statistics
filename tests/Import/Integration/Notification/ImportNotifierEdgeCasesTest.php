<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Notification;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Application\Service\ImportMilestoneRecorder;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\UserImportMilestone;
use App\Import\Domain\Enum\ImportMilestoneType;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Notification\ImportMilestoneNotifier;
use App\Import\Infrastructure\Notification\ImportRunNotifier;
use App\Notification\Application\Contract\NotificationInboxQueryInterface;
use App\Notification\UI\ViewModel\NotificationViewFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

final class ImportNotifierEdgeCasesTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::mockTime('2026-03-15 10:00:00');
    }

    public function testMilestonePersistsAndHydratesWithoutRun(): void
    {
        $user = UserFactory::createOne();
        $entityManager = $this->entityManager();
        $milestone = new UserImportMilestone($user, ImportMilestoneType::FirstImport, new \DateTimeImmutable('2026-10-22 10:00:00'));
        $entityManager->persist($milestone);
        $entityManager->flush();
        $entityManager->clear();

        $loaded = $entityManager->find(UserImportMilestone::class, $milestone->getId());

        self::assertInstanceOf(UserImportMilestone::class, $loaded);
        self::assertSame($this->connection()->fetchOne('SELECT milestone_type FROM user_import_milestone WHERE id = ?', [$milestone->getId()]), $loaded->getMilestoneType()->value);
        self::assertSame('2026-10-22 10:00:00', $loaded->getAchievedAt()->format('Y-m-d H:i:s'));
        self::assertNull($loaded->getImportRun());
    }

    public function testRecorderSkipsImportsWithoutCreator(): void
    {
        $import = new Import();

        $milestone = new ImportMilestoneRecorder()->recordFirstImport($this->connection(), $import, Uuid::v7(), new \DateTimeImmutable('2026-03-15 10:00:00'));

        self::assertNull($milestone);
    }

    public function testMilestoneWithoutRunIsKeptButNotAnnounced(): void
    {
        $user = UserFactory::createOne();
        $milestone = new UserImportMilestone($user, ImportMilestoneType::FirstImport, new \DateTimeImmutable('2026-03-15 10:00:00'));
        $this->entityManager()->persist($milestone);
        $this->entityManager()->flush();

        self::getContainer()->get(ImportMilestoneNotifier::class)->notify($milestone);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM notification WHERE recipient_id = ?', [$user->getId()]), 'no hospital to scope the text to');
    }

    public function testFirstImportIsScopedToTheHospital(): void
    {
        $creator = UserFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => UserFactory::new()]);
        $milestone = $this->savedMilestone($creator, ImportFactory::createOne(['name' => 'Januar', 'hospital' => $hospital, 'createdBy' => $creator, 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::PENDING, 'runCount' => 0]));

        self::getContainer()->get(ImportMilestoneNotifier::class)->notify($milestone);

        $row = $this->connection()->fetchAssociative('SELECT access_scope, scope_reference_id, parameters FROM notification WHERE recipient_id = ?', [$creator->getId()]);
        self::assertIsArray($row);
        self::assertSame(['hospital', $hospital->getId(), ['importName' => 'Januar']], [$row['access_scope'], $row['scope_reference_id'], json_decode((string) $row['parameters'], true)]);
    }

    public function testFirstImportIsRedactedForACreatorWithoutAccessToTheHospital(): void
    {
        $creator = UserFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => UserFactory::new()]);
        $milestone = $this->savedMilestone($creator, ImportFactory::createOne(['name' => 'Januar', 'hospital' => $hospital, 'createdBy' => $creator, 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::PENDING, 'runCount' => 0]));
        self::getContainer()->get(ImportMilestoneNotifier::class)->notify($milestone);
        $notificationId = (int) $this->connection()->fetchOne('SELECT id FROM notification WHERE recipient_id = ?', [$creator->getId()]);
        $entry = self::getContainer()->get(NotificationInboxQueryInterface::class)->find((int) $creator->getId(), $notificationId);
        self::assertNotNull($entry);

        // The creator has no access to the hospital (any more): the entry is shown without the import's name.
        $views = self::getContainer()->get(NotificationViewFactory::class)->build($creator, [$entry]);

        self::assertTrue($views[0]->isRedacted);
        self::assertFalse($views[0]->hasLink);
    }

    public function testMilestoneSurvivesTheDeletionOfItsImport(): void
    {
        $creator = UserFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => HospitalFactory::createOne(['owner' => UserFactory::new()]), 'createdBy' => $creator, 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::PENDING, 'runCount' => 0]);
        $milestoneId = $this->savedMilestone($creator, $import)->getId();

        $this->connection()->executeStatement('DELETE FROM import WHERE id = ?', [$import->getId()]);

        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(UserImportMilestone::class, $milestoneId);
        self::assertInstanceOf(UserImportMilestone::class, $reloaded);
        self::assertNull($reloaded->getImportRun());
    }

    public function testMilestoneOfADeletedImportIsNotAnnounced(): void
    {
        $creator = UserFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => HospitalFactory::createOne(['owner' => UserFactory::new()]), 'createdBy' => $creator, 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::PENDING, 'runCount' => 0]);
        $milestoneId = $this->savedMilestone($creator, $import)->getId();
        $this->connection()->executeStatement('DELETE FROM import WHERE id = ?', [$import->getId()]);
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(UserImportMilestone::class, $milestoneId);
        self::assertInstanceOf(UserImportMilestone::class, $reloaded);

        self::getContainer()->get(ImportMilestoneNotifier::class)->notify($reloaded);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM notification WHERE recipient_id = ?', [$creator->getId()]));
    }

    public function testUnsavedMilestoneIsIgnored(): void
    {
        $milestone = new UserImportMilestone(UserFactory::createOne(), ImportMilestoneType::FirstImport, new \DateTimeImmutable('2026-03-15 10:00:00'));

        self::getContainer()->get(ImportMilestoneNotifier::class)->notify($milestone);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM notification'));
    }

    public function testOpenRunIsNotAnnounced(): void
    {
        $creator = UserFactory::createOne();
        $importId = $this->pendingImportId($creator);
        $open = self::getContainer()->get(ImportRunLifecycle::class)->register($importId, ImportRunTrigger::Upload, $creator->getId());

        self::getContainer()->get(ImportRunNotifier::class)->notify($open);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM notification'));
    }

    public function testSupersededRunIsNotAnnounced(): void
    {
        $creator = UserFactory::createOne();
        $importId = $this->pendingImportId($creator);
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $superseded = $lifecycle->register($importId, ImportRunTrigger::Upload, $creator->getId());
        $lifecycle->register($importId, ImportRunTrigger::Upload, $creator->getId());
        $this->entityManager()->refresh($superseded);

        self::getContainer()->get(ImportRunNotifier::class)->notify($superseded);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM notification'));
    }

    public function testCompletedRunOfAnImportWithoutHospitalIsNotAnnounced(): void
    {
        $creator = UserFactory::createOne();
        $importId = $this->pendingImportId($creator);
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($importId, ImportRunTrigger::Upload, $creator->getId());
        $this->connection()->executeStatement("UPDATE import_run SET status = 'completed' WHERE id = ?", [$run->getId()->toRfc4122()]);
        $this->entityManager()->refresh($run);
        $withoutHospital = $this->entityManager()->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $withoutHospital);
        $withoutHospital->setHospital(null);

        self::getContainer()->get(ImportRunNotifier::class)->notify($run);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM notification'));
    }

    private function savedMilestone(User $creator, Import $import): UserImportMilestone
    {
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register((int) $import->getId(), ImportRunTrigger::Upload, $creator->getId());
        $milestone = new UserImportMilestone($creator, ImportMilestoneType::FirstImport, new \DateTimeImmutable('2026-03-15 10:00:00'), $run);
        $this->entityManager()->persist($milestone);
        $this->entityManager()->flush();

        return $milestone;
    }

    private function pendingImportId(User $creator): int
    {
        return (int) ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['owner' => UserFactory::new()]),
            'createdBy' => $creator,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'runCount' => 0,
        ])->getId();
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
