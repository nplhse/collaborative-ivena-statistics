<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\Query;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\TermsAcceptance;
use App\User\Domain\Enum\TermsAcceptanceKind;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Query\AccountHistoryQuery;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The history that blocks a hard delete (ADR 052, section 7): personal state does not count, records of others and
 * the upload authority do.
 */
#[CoversClass(AccountHistoryQuery::class)]
final class AccountHistoryQueryTest extends DatabaseKernelTestCase
{
    public function testPersonalStateIsNoHistory(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        NotificationFactory::createOne(['recipient' => $alice]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TermsAcceptance($alice, TermsAcceptanceKind::Terms, '2026-11', 'de', null, new \DateTimeImmutable('2026-11-01 10:00:00')));
        $entityManager->flush();

        self::assertSame([], $this->query()->references((int) $alice->getId()));
    }

    public function testRecordsOfOthersAndTheUploadAuthorityAreHistory(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        $hospital = HospitalFactory::createOne(['owner' => null, 'createdBy' => $alice, 'updatedBy' => $admin]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TermsAcceptance($alice, TermsAcceptanceKind::UploadAuthority, '2026-11', 'de', str_repeat('a', 64), new \DateTimeImmutable('2026-11-02 10:00:00'), $hospital));
        $entityManager->flush();

        $references = $this->query()->references((int) $alice->getId());

        // The hospital factory may also let alice create master data (state, dispatch area); that is history as well.
        self::assertSame(1, $references['hospital.created_by_id'] ?? null);
        self::assertSame(1, $references['terms_acceptance.user_id'] ?? null);
    }

    public function testABatchRunStartedByTheAccountIsHistory(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $bob = UserFactory::createOne(['username' => 'bob']);
        self::getContainer()->get(Connection::class)->insert('import_batch_run', [
            'status' => 'finished',
            'options' => json_encode(['initiatedByUserId' => $alice->getId()], \JSON_THROW_ON_ERROR),
            'started_at' => '2026-12-01 10:00:00',
            'created_at' => '2026-12-01 10:00:00',
        ]);

        self::assertSame(['import_batch_run.options' => 1], $this->query()->references((int) $alice->getId()));
        self::assertSame([], $this->query()->references((int) $bob->getId()));
    }

    public function testAReminderDispatchToTheAccountIsHistory(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $hospital = HospitalFactory::createOne(['owner' => null]);
        self::getContainer()->get(Connection::class)->insert('monthly_reminder_dispatch', [
            'hospital_id' => $hospital->getId(),
            'reporting_period' => '2026-11',
            'trigger' => 'scheduler',
            'sent_at' => '2026-12-01 08:00:00',
            'status' => 'sent',
            'recipient_id' => $alice->getId(),
        ]);

        self::assertSame(1, $this->query()->references((int) $alice->getId())['monthly_reminder_dispatch.recipient_id'] ?? null);
    }

    private function query(): AccountHistoryQuery
    {
        return self::getContainer()->get(AccountHistoryQuery::class);
    }
}
