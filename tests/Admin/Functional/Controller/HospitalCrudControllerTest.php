<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class HospitalCrudControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testHospitalIndexOmitsTimestampColumns(): void
    {
        $client = $this->createAdminClient();
        HospitalFactory::createOne(['name' => 'Klinikum Nord']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Name', 'Owner', 'Participation'],
            array_values(array_intersect(['Name', 'Owner', 'Participation', 'Created', 'Updated'], $headers)),
        );
    }

    public function testHospitalIndexShowsTheUploadCycleOfEachHospital(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createAdminClient();
        // Monthly uploads, cycle 31 days: on track up to 46 days, delayed up to 93, late after that (#770).
        $this->hospitalWithUploads('Klinikum On Track', ['2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01']);
        $this->hospitalWithUploads('Klinikum Delayed', ['2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01']);
        $this->hospitalWithUploads('Klinikum Late', ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        $this->hospitalWithUploads('Klinikum Few Uploads', ['2026-11-01']);
        $this->hospitalWithUploads('Klinikum Not Participating', ['2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01'], false);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital');

        self::assertResponseIsSuccessful();
        $badges = [];
        $crawler->filter('table tbody tr')->each(static function (Crawler $row) use (&$badges): void {
            $name = trim($row->filter('td')->eq(1)->text());
            if (str_starts_with($name, 'Klinikum ')) {
                $badge = $row->filter('td span.badge[title], td span.text-muted');
                $badges[$name] = trim($badge->last()->text());
            }
        });
        ksort($badges);
        self::assertSame([
            'Klinikum Delayed' => 'Delayed (59 days)',
            'Klinikum Few Uploads' => 'No regular cycle',
            'Klinikum Late' => 'Late (120 days)',
            'Klinikum Not Participating' => '—',
            'Klinikum On Track' => 'On track',
        ], $badges);
    }

    public function testHospitalDetailShowsAccessGrantsAndTheReminderActions(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();
        HospitalAccessGrantFactory::createOne(['hospital' => $hospital, 'user' => UserFactory::createOne(['username' => 'grant-member'])]);

        $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Access grants');
        self::assertSelectorTextContains('body', 'grant-member');
        self::assertSelectorTextContains('body', $hospital->getCreatedAt()->format('d.m.Y H:i'));
        self::assertSelectorExists('form[method="POST"].action-sendMonthlyReminder');
        self::assertSelectorExists('a.action-reminderHistory');
    }

    public function testTheReminderConfirmationNamesTheHospitalAndTheOwnersUsernameWithoutADisplayName(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertSame(
            'Send the data import reminder for Klinikum Nord to hospital-owner now?',
            $crawler->filter('button.action-sendMonthlyReminder')->first()->attr('data-action-confirmation-message'),
        );
    }

    public function testSendingTheReminderMailsTheOwnerOnceAsAManualReminder(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();
        $link = $this->sendReminderUrl($client, $hospital);
        self::assertMatchesRegularExpression('/requestId=[0-9a-f-]{36}/', $link);

        $client->request(Request::METHOD_POST, $link);

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM notification_deduplication WHERE deduplication_key LIKE 'engagement.monthly_reminder:%:manual:%'",
        ));
    }

    public function testASecondReminderWithinTheLockWindowIsRefusedWithTheSendersMessage(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();
        $client->request(Request::METHOD_POST, $this->sendReminderUrl($client, $hospital));

        // A newly rendered action has a new request id, so only the sender's lock window refuses it.
        $client->request(Request::METHOD_POST, $this->sendReminderUrl($client, $hospital));

        self::assertResponseRedirects();
        // The mailer assertions see the mails of all requests of the client (Symfony 8.2): still only the first one.
        self::assertEmailCount(1);
        self::assertStringContainsString('A reminder was sent recently.', $client->followRedirect()->filter('body')->text());
    }

    /**
     * #2507: the reminder is sent only on POST with the CSRF token of the rendered action.
     */
    public function testTheReminderIsNotSentOnGetOrWithAnInvalidToken(): void
    {
        $client = $this->createAdminClient();
        $hospital = $this->hospitalWithOwner();
        $link = $this->sendReminderUrl($client, $hospital);

        $client->request(Request::METHOD_GET, $link);
        // The POST-only route does not match; depending on the path the CMS page route answers 404 instead of 405.
        self::assertTrue($client->getResponse()->isClientError());

        $client->request(Request::METHOD_POST, (string) preg_replace('/token=[^&]+/', 'token=invalid', $link));
        self::assertResponseRedirects();
        self::assertStringContainsString('The reminder was not sent', $client->followRedirect()->filter('body')->text());

        self::assertEmailCount(0);
    }

    /** The URL the send-reminder form of the hospital detail page posts to. */
    private function sendReminderUrl(KernelBrowser $client, Hospital $hospital): string
    {
        return (string) $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId())
            ->filter('form.action-sendMonthlyReminder')->first()->attr('action');
    }

    public function testDetailShowsTheClassificationInGermanForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $hospital = HospitalFactory::createOne([
            'location' => HospitalLocation::RURAL,
            'tier' => HospitalTier::FULL,
            'size' => HospitalSize::LARGE,
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertResponseIsSuccessful();
        $values = $crawler->filter('.field-value')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Ländlich', 'Umfassend', 'Groß'],
            array_values(array_intersect(['Ländlich', 'Umfassend', 'Groß', 'Rural'], $values)),
        );
    }

    public function testEditFormOffersGermanChoicesForAGermanAdmin(): void
    {
        $client = $this->createAdminClient('de');
        $hospital = HospitalFactory::createOne();

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId().'/edit');

        self::assertResponseIsSuccessful();
        $options = static fn (string $field): array => array_values(array_filter($crawler
            ->filter('select[name="Hospital['.$field.']"] option')
            ->each(static fn (Crawler $node): string => trim($node->text()))));
        self::assertSame(
            [['Städtisch', 'Gemischt', 'Ländlich'], ['Basis', 'Erweitert', 'Umfassend'], ['Klein', 'Mittel', 'Groß']],
            [$options('location'), $options('tier'), $options('size')],
        );
    }

    public function testEditFormStoresTheSelectedEnumCases(): void
    {
        $client = $this->createAdminClient();
        $hospital = HospitalFactory::createOne([
            'location' => HospitalLocation::URBAN,
            'tier' => HospitalTier::BASIC,
            'size' => HospitalSize::SMALL,
        ]);
        $form = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId().'/edit')
            ->selectButton('Save changes')->form();
        $form['Hospital[location]'] = 'Mixed';
        $form['Hospital[tier]'] = 'Extended';
        $form['Hospital[size]'] = 'Large';

        $client->submit($form);

        self::assertResponseRedirects();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $stored = $entityManager->find(Hospital::class, $hospital->getId());
        self::assertInstanceOf(Hospital::class, $stored);
        self::assertSame(
            [HospitalLocation::MIXED, HospitalTier::EXTENDED, HospitalSize::LARGE],
            [$stored->getLocation(), $stored->getTier(), $stored->getSize()],
        );
    }

    /**
     * A chosen rhythm replaces the derived cycle in the badge; the tooltip names both (ADR 051). On 29 November 2026,
     * monthly uploads until 1 October (59 days, derived cycle 31: "delayed") are on track for a quarterly rhythm; a
     * yearly rhythm with one import on 1 December 2025 (363 days) is on track without an observed cycle; a rhythm
     * without any import is "No import yet".
     */
    public function testHospitalIndexJudgesAChosenRhythmByItsDeadlines(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createAdminClient();
        $this->hospitalWithUploads('Klinikum Quarterly', ['2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01'], rhythm: SubmissionRhythm::Quarterly);
        $this->hospitalWithUploads('Klinikum Yearly', ['2025-12-01'], rhythm: SubmissionRhythm::Yearly);
        $this->hospitalWithUploads('Klinikum Monthly No Import', [], rhythm: SubmissionRhythm::Monthly);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Klinikum Monthly No Import' => 'No import yet', 'Klinikum Quarterly' => 'On track', 'Klinikum Yearly' => 'On track'],
            $this->columnByHospital($crawler, 'Import cycle'),
        );
        $titles = [];
        foreach (['Klinikum Quarterly', 'Klinikum Yearly', 'Klinikum Monthly No Import'] as $name) {
            $titles[$name] = $crawler->filter('table tbody tr')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), $name.' '))->filter('td span.badge[title]')->last()->attr('title');
        }
        self::assertSame([
            'Klinikum Quarterly' => 'Last import 59 days ago. Chosen: quarterly, observed: about every 31 days',
            'Klinikum Yearly' => 'Last import 363 days ago. Chosen: yearly, no regular cycle observed',
            'Klinikum Monthly No Import' => 'Rhythm chosen, but no completed import yet',
        ], $titles);
    }

    /**
     * The list shows the status only (checked above); the detail page adds the days, the chosen rhythm and the
     * observed cycle as text.
     */
    public function testHospitalDetailSpellsOutTheImportCycle(): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createAdminClient();
        $this->hospitalWithUploads('Klinikum Quarterly', ['2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01'], rhythm: SubmissionRhythm::Quarterly);
        $hospital = HospitalFactory::repository()->findOneBy(['name' => 'Klinikum Quarterly']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital?->getId());

        self::assertResponseIsSuccessful();
        $rows = [];
        $crawler->filter('.field-group, .field-text')->each(static function (Crawler $row) use (&$rows): void {
            $label = $row->filter('.field-label');
            $value = $row->filter('.field-value');
            if ($label->count() > 0 && $value->count() > 0) {
                $rows[trim($label->text())] = trim($value->text());
            }
        });
        self::assertSame([
            'Import cycle' => 'On track',
            'Last import' => '59 days ago',
            'Deadlines' => 'From the chosen rhythm: delayed after 120 days, late after 182 days',
            'Observed cycle' => 'about every 31 days',
        ], array_intersect_key($rows, array_flip(['Import cycle', 'Last import', 'Deadlines', 'Observed cycle'])));
    }

    /**
     * Without an assessment the badge explains why, and the detail rows show a dash.
     */
    public function testHospitalDetailExplainsAMissingAssessment(): void
    {
        $client = $this->createAdminClient();
        $hospital = HospitalFactory::createOne(['isParticipating' => true, 'submissionRhythm' => SubmissionRhythm::Monthly]);

        $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Import cycle No import yet');
        self::assertSelectorTextContains('body', 'Rhythm chosen, but no completed import yet Last import — Deadlines — Observed cycle —');
    }

    /**
     * Same hospitals as the upload cycle test, filtered by the computed status; "none" keeps participating
     * hospitals without an assessment only, never the ones that do not take part.
     *
     * @param list<string> $values
     * @param list<string> $expected
     */
    #[DataProvider('importCycleStatusFilterProvider')]
    public function testHospitalIndexFiltersByImportCycleStatus(string $comparison, array $values, array $expected): void
    {
        self::mockTime('2026-11-29 12:00:00');
        $client = $this->createAdminClient();
        $this->hospitalWithUploads('Klinikum On Track', ['2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01']);
        $this->hospitalWithUploads('Klinikum Delayed', ['2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01']);
        $this->hospitalWithUploads('Klinikum Late', ['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01']);
        $this->hospitalWithUploads('Klinikum Few Uploads', ['2026-11-01']);
        $this->hospitalWithUploads('Klinikum Not Participating', ['2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01'], false);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital', [
            'filters' => ['uploadCycle' => ['comparison' => $comparison, 'value' => $values]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame($expected, array_keys($this->columnByHospital($crawler, 'Import cycle')));
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function importCycleStatusFilterProvider(): array
    {
        return [
            'late' => ['=', ['late'], ['Klinikum Late']],
            'delayed or late' => ['=', ['delayed', 'late'], ['Klinikum Delayed', 'Klinikum Late']],
            'no assessment' => ['=', ['none'], ['Klinikum Few Uploads']],
            'not on track' => ['!=', ['on_track'], ['Klinikum Delayed', 'Klinikum Few Uploads', 'Klinikum Late', 'Klinikum Not Participating']],
        ];
    }

    /**
     * The rhythm column names a chosen rhythm; a participating hospital without one gets a grey "Not chosen" badge
     * (ADR 051), a hospital that does not participate a dash.
     */
    public function testHospitalIndexShowsTheSubmissionRhythm(): void
    {
        $client = $this->createAdminClient();
        HospitalFactory::createOne(['name' => 'Klinikum Quarterly', 'isParticipating' => true, 'submissionRhythm' => SubmissionRhythm::Quarterly]);
        HospitalFactory::createOne(['name' => 'Klinikum Not Chosen', 'isParticipating' => true]);
        HospitalFactory::createOne(['name' => 'Klinikum Not Participating', 'isParticipating' => false]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital');

        self::assertResponseIsSuccessful();
        self::assertSame(['Klinikum Not Chosen' => 'Not chosen', 'Klinikum Not Participating' => '—', 'Klinikum Quarterly' => 'Quarterly'], $this->columnByHospital($crawler, 'Expected import rhythm'));
        self::assertCount(1, $crawler->filter('td span.badge.badge-secondary:contains("Not chosen")'));
    }

    public function testHospitalDetailExplainsAMissingSubmissionRhythm(): void
    {
        $client = $this->createAdminClient();
        $hospital = HospitalFactory::createOne(['isParticipating' => true]);

        $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospital->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'No rhythm chosen: the reminder is monthly and the cycle is derived from previous imports.');
    }

    public function testEditFormStoresAndClearsTheSubmissionRhythmWithAnAuditEntry(): void
    {
        $client = $this->createAdminClient();
        $hospital = HospitalFactory::createOne();
        $hospitalId = (int) $hospital->getId();

        foreach (['yearly' => SubmissionRhythm::Yearly, '' => null] as $value => $expected) {
            $form = $client->request(Request::METHOD_GET, '/admin/hospital/'.$hospitalId.'/edit')
                ->selectButton('Save changes')->form();
            $form['Hospital[submissionRhythm]'] = (string) $value;
            $client->submit($form);

            self::assertResponseRedirects();
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $entityManager->clear();
            self::assertSame($expected, $entityManager->find(Hospital::class, $hospitalId)?->getSubmissionRhythm());
        }

        $changes = array_map(
            static fn (AuditEntry $entry): mixed => $entry->getChanges()['submissionRhythm'] ?? null,
            self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditEntry::class)->findBy(
                ['entityClass' => Hospital::class, 'entityId' => (string) $hospitalId, 'intent' => 'hospital.admin.updated'],
                ['id' => 'ASC'],
            ),
        );
        self::assertSame([['old' => null, 'new' => 'yearly'], ['old' => 'yearly', 'new' => null]], $changes);
    }

    /**
     * "Not chosen" selects NULL next to the stored values; "is not" keeps the others, NULL included only when
     * "Not chosen" is not selected.
     *
     * @param list<string> $values
     * @param list<string> $expected
     */
    #[DataProvider('submissionRhythmFilterProvider')]
    public function testHospitalIndexFiltersBySubmissionRhythm(string $comparison, array $values, array $expected): void
    {
        $client = $this->createAdminClient();
        HospitalFactory::createOne(['name' => 'Klinikum Monthly', 'submissionRhythm' => SubmissionRhythm::Monthly]);
        HospitalFactory::createOne(['name' => 'Klinikum Quarterly', 'submissionRhythm' => SubmissionRhythm::Quarterly]);
        HospitalFactory::createOne(['name' => 'Klinikum Yearly', 'submissionRhythm' => SubmissionRhythm::Yearly]);
        HospitalFactory::createOne(['name' => 'Klinikum Not Chosen']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital', [
            'filters' => ['submissionRhythm' => ['comparison' => $comparison, 'value' => $values]],
        ]);

        self::assertResponseIsSuccessful();
        $names = array_keys($this->columnByHospital($crawler, 'Expected import rhythm'));
        sort($names);
        self::assertSame($expected, $names);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function submissionRhythmFilterProvider(): array
    {
        return [
            'not chosen' => ['=', ['__none__'], ['Klinikum Not Chosen']],
            'quarterly or not chosen' => ['=', ['quarterly', '__none__'], ['Klinikum Not Chosen', 'Klinikum Quarterly']],
            'not yearly' => ['!=', ['yearly'], ['Klinikum Monthly', 'Klinikum Not Chosen', 'Klinikum Quarterly']],
            'neither monthly nor not chosen' => ['!=', ['monthly', '__none__'], ['Klinikum Quarterly', 'Klinikum Yearly']],
        ];
    }

    /**
     * Cell text of one index column for every hospital whose name starts with "Klinikum ".
     *
     * @return array<string, string>
     */
    private function columnByHospital(Crawler $crawler, string $header): array
    {
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $node): string => trim($node->text()));
        $column = array_search($header, $headers, true);
        self::assertIsInt($column, $header.' column missing');

        $cells = [];
        $crawler->filter('table tbody tr')->each(static function (Crawler $row) use (&$cells, $column): void {
            $name = trim($row->filter('td')->eq(1)->text());
            if (str_starts_with($name, 'Klinikum ')) {
                $cells[$name] = trim($row->filter('td')->eq($column)->text());
            }
        });
        ksort($cells);

        return $cells;
    }

    private function createAdminClient(string $locale = 'en'): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'hospital-admin', 'locale' => $locale]));

        return $client;
    }

    /**
     * @param list<string> $days
     */
    private function hospitalWithUploads(string $name, array $days, bool $participating = true, ?SubmissionRhythm $rhythm = null): void
    {
        $hospital = HospitalFactory::createOne(['name' => $name, 'isParticipating' => $participating, 'submissionRhythm' => $rhythm]);
        foreach ($days as $day) {
            ImportFactory::createOne([
                'hospital' => $hospital,
                'createdAt' => new \DateTimeImmutable($day.' 09:00'),
                'status' => ImportStatus::COMPLETED,
                'type' => ImportType::ALLOCATION,
            ]);
        }
    }

    private function hospitalWithOwner(): Hospital
    {
        return HospitalFactory::createOne([
            'name' => 'Klinikum Nord',
            'isParticipating' => true,
            'owner' => UserFactory::createOne(['username' => 'hospital-owner', 'displayName' => null]),
        ]);
    }
}
