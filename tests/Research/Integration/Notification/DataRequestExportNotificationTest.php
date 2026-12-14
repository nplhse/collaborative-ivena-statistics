<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Notification;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestQueryService;
use App\Research\Application\DataRequest\DataRequestReleaseService;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestRelease;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\VoteChoice;
use App\Research\Infrastructure\Notification\DataRequestReminders;
use App\Tests\Research\Integration\Export\ExportFixtureTrait;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Who hears what about a release and its export (ADR 045): the recipient of the release, the provided archive and the
 * deadlines, administrators of problems. The release is created on 2026-12-01 09:00 and valid until 2027-03-01 09:00;
 * an archive provided then is downloadable until 2026-12-08 09:00.
 */
#[ResetDatabase]
final class DataRequestExportNotificationTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ExportFixtureTrait;
    use Factories;

    private const string TOTAL = 'SELECT count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a';
    private const string FAILING = 'SELECT count(*) / 0 AS broken, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a';

    private User $applicant;

    private User $admin;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-12-01 09:00');
        $this->applicant = UserFactory::new()->asParticipant()->create();
        $this->admin = UserFactory::new()->asAdmin()->create();
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove(glob(self::getContainer()->getParameter('app.research.exports_dir').'/*') ?: []);
        parent::tearDown();
    }

    public function testTheRecipientHearsOfTheRelease(): void
    {
        $request = $this->approved(self::TOTAL);

        $this->releases()->release($this->admin, $request, false);

        self::assertContains('research.export:released', $this->types($this->applicant));
    }

    public function testTheRecipientHearsOfTheProvidedArchive(): void
    {
        $this->seedHospitals();
        $release = $this->released(self::TOTAL);

        $this->releases()->start($this->applicant, $release);

        self::assertContains('research.export:provided', $this->types($this->applicant));
    }

    public function testAdministratorsHearOfAFailedExport(): void
    {
        $this->seedHospitals();
        $release = $this->released(self::FAILING);

        $this->releases()->start($this->applicant, $release);

        self::assertContains('research.admin:failed', $this->types($this->admin));
    }

    public function testTheRecipientIsRemindedWithinFourteenDaysBeforeTheReleaseEnds(): void
    {
        $this->released(self::TOTAL);

        $this->reminders()->send(new \DateTimeImmutable('2027-02-15 10:00'));

        self::assertContains('research.export:release_expiring', $this->types($this->applicant));
    }

    public function testTheRecipientIsRemindedOnceWithinADayBeforeTheDownloadEnds(): void
    {
        $this->seedHospitals();
        $this->releases()->start($this->applicant, $this->released(self::TOTAL));
        $this->reminders()->send(new \DateTimeImmutable('2026-12-07 10:00'));

        $this->reminders()->send(new \DateTimeImmutable('2026-12-07 11:00'));

        self::assertSame(1, array_count_values($this->types($this->applicant))['research.export:download_expiring'] ?? 0);
    }

    private function released(string $sql): DataRequestRelease
    {
        return $this->releases()->release($this->admin, $this->approved($sql), false);
    }

    /** An approved request of the applicant with the checked aggregated query "q". */
    private function approved(string $sql): DataRequest
    {
        $draft = new DataRequestDraft();
        $draft->title = 'Stroke pathways';
        $draft->summary = 'Summary';
        $draft->institution = 'University';
        $draft->purpose = 'Purpose';
        $draft->periodFrom = new \DateTimeImmutable('2024-01-01');
        $draft->periodTo = new \DateTimeImmutable('2024-12-31');
        $draft->population = 'All allocations';
        $draft->variables = 'Month';
        $draft->granularity = 'Month';
        $draft->recipients = 'Team';
        $draft->description = 'Description';
        $draft->dataNeeds = 'Data needs';
        $draft->responsiblePersons = 'Dr. A';
        $draft->conflictsOfInterest = 'none';
        $draft->ethics = 'Not needed';

        $service = self::getContainer()->get(DataRequestService::class);
        $request = $service->createDraft($this->applicant, $draft);
        $service->submit($this->applicant, $request);
        $member = UserFactory::new()->asBoardMember()->create();
        $review = self::getContainer()->get(DataRequestReviewService::class);
        $review->openRound($member, $request);
        $review->castVote($member, $request, VoteChoice::Approve, null);
        self::getContainer()->get(DataRequestQueryService::class)->add($this->admin, $request, 'q', 'Description.', QueryKind::Aggregated, $sql);

        return $request;
    }

    /**
     * Type and occasion of each notification of the recipient, for example "research.export:provided".
     *
     * @return list<string>
     */
    private function types(User $recipient): array
    {
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT type, parameters FROM notification WHERE recipient_id = ? ORDER BY id', [$recipient->getId()]);

        return array_map(static function (array $row): string {
            /** @var array<string, mixed> $parameters */
            $parameters = json_decode((string) $row['parameters'], true, flags: \JSON_THROW_ON_ERROR);

            return (string) $row['type'].(isset($parameters['kind']) ? ':'.(string) $parameters['kind'] : '');
        }, $rows);
    }

    private function reminders(): DataRequestReminders
    {
        return self::getContainer()->get(DataRequestReminders::class);
    }

    private function releases(): DataRequestReleaseService
    {
        return self::getContainer()->get(DataRequestReleaseService::class);
    }
}
