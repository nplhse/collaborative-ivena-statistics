<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\EventSubscriber;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\DTO\ImportRunOutcome;
use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunStatus;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationPreferenceTestState;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mime\Address;

final class ImportFailedNotificationSubscriberTest extends DatabaseKernelTestCase
{
    private ImportRunLifecycle $lifecycle;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testFailedRunNotifiesSystemRecipientsWithItsReasonCode(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $adminWhoSwitchedItOff = $this->adminWhoSwitchedOffFailedImports();
        $creator = UserFactory::createOne();
        $importId = $this->createImport($creator, 'Broken allocation import');
        $context = $this->startedRun($importId, $creator);

        self::assertTrue($this->lifecycle->fail($context, ImportRunReasonCode::NoRows));

        $rows = $this->connection->fetchAllAssociative("SELECT * FROM notification WHERE recipient_id = ? AND type = 'admin.import_failed'", [$admin->getId()]);
        self::assertCount(1, $rows);
        self::assertSame(
            ['importName' => 'Broken allocation import', 'hospitalName' => 'Notify Hospital', 'rowsTotal' => null, 'reason' => 'no_rows'],
            json_decode((string) $rows[0]['parameters'], true),
        );
        self::assertSame('role', $rows[0]['access_scope']);
        self::assertSame('ROLE_ADMIN', $rows[0]['required_role']);
        self::assertSame('high', $rows[0]['priority']);
        self::assertSame('app_import_show', $rows[0]['action_route']);
        self::assertSame(['import.failed'], $this->types($creator), 'the creator only gets the user notification');
        self::assertSame([], $this->types($adminWhoSwitchedItOff));
    }

    public function testFailedRunEmailsSystemRecipients(): void
    {
        UserFactory::new()->asAdmin()->create(['email' => 'admin-import@example.test']);
        $creator = UserFactory::createOne();
        $importId = $this->createImport($creator, 'Broken allocation import');
        $context = $this->startedRun($importId, $creator);

        $this->lifecycle->fail($context, ImportRunReasonCode::NoRows);

        $email = $this->emailTo('admin-import@example.test');
        self::assertSame('Import „Broken allocation import“ failed', $email->getSubject());
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('Notify Hospital', $html);
        self::assertStringContainsString('The file contains no rows.', $html);
        self::assertStringContainsString('/import/'.$importId, $html);
    }

    public function testSecondEventForTheSameRunCreatesNothingNew(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['email' => 'admin-import@example.test']);
        $creator = UserFactory::createOne();
        $importId = $this->createImport($creator, 'Broken allocation import');
        $context = $this->startedRun($importId, $creator);
        $this->lifecycle->fail($context, ImportRunReasonCode::NoRows);

        // E.g. from a retry, with the raw error of the worker.
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(
            new ImportFailed($importId, 'raw error', $context->runId->toRfc4122(), ImportRunReasonCode::NoRows),
        );

        self::assertSame(['admin.import_failed'], $this->types($admin));
        self::assertStringNotContainsString('raw error', (string) $this->emailTo('admin-import@example.test')->getHtmlBody(), 'one email, without the raw error');
    }

    #[DataProvider('eventsWithoutAKnownRun')]
    public function testFailedEventWithoutAKnownRunNotifiesNoAdmin(?string $error, ?string $runId): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $importId = $this->createImport(UserFactory::createOne(), 'Fine import');

        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ImportFailed($importId, $error, $runId));

        self::assertSame([], $this->types($admin));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function eventsWithoutAKnownRun(): iterable
    {
        yield 'legacy message without run' => ['legacy message without run', null];
        yield 'invalid run id' => [null, 'not-a-uuid'];
        yield 'unknown run id' => [null, '0193a5d0-0000-7000-8000-000000000000'];
    }

    public function testFailedEventForACompletedRunNotifiesNoAdmin(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $creator = UserFactory::createOne();
        $importId = $this->createImport($creator, 'Fine import');
        $context = $this->startedRun($importId, $creator);
        $this->lifecycle->finish($context, static fn (): ImportRunOutcome => new ImportRunOutcome(ImportRunStatus::Completed, 5, 5, 0));

        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(new ImportFailed($importId, null, $context->runId->toRfc4122()));

        self::assertSame([], $this->types($admin));
    }

    public function testNoRecipientsMeansNoAdminNotification(): void
    {
        $creator = UserFactory::createOne();
        $importId = $this->createImport($creator, 'Nobody listens');
        $context = $this->startedRun($importId, $creator);

        $this->lifecycle->fail($context, ImportRunReasonCode::InvalidFile);

        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'admin.import_failed'"));
    }

    private function adminWhoSwitchedOffFailedImports(): User
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $preferences = new NotificationPreferenceTestState($this->connection);
        $preferences->switchOff($admin, 'admin.import_failed', 'in_app');
        $preferences->switchOff($admin, 'admin.import_failed', 'email');

        return $admin;
    }

    private function startedRun(int $importId, User $creator): ImportRunContext
    {
        $run = $this->lifecycle->register($importId, ImportRunTrigger::Upload, $creator->getId());
        $context = $this->lifecycle->start(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $context);

        return $context;
    }

    private function createImport(User $creator, string $name): int
    {
        $hospital = HospitalFactory::createOne(['owner' => $creator, 'name' => 'Notify Hospital']);

        return (int) ImportFactory::createOne([
            'name' => $name,
            'hospital' => $hospital,
            'createdBy' => $creator,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'runCount' => 0,
        ])->getId();
    }

    /**
     * @return list<string>
     */
    private function types(User $user): array
    {
        return array_map(strval(...), $this->connection->fetchFirstColumn('SELECT type FROM notification WHERE recipient_id = ? ORDER BY type', [$user->getId()]));
    }

    private function emailTo(string $address): TemplatedEmail
    {
        $emails = array_values(array_filter(
            self::getMailerMessages(),
            static fn (object $message): bool => $message instanceof TemplatedEmail
                && \in_array($address, array_map(static fn (Address $to): string => $to->getAddress(), $message->getTo()), true),
        ));
        self::assertCount(1, $emails, \sprintf('One email to %s.', $address));

        return $emails[0];
    }
}
