<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Integration\Application\WhatsNew;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Onboarding\Application\WhatsNew\WhatsNewItemOverview;
use App\Onboarding\Application\WhatsNew\WhatsNewOverviewService;
use App\Onboarding\Application\WhatsNew\WhatsNewService;
use App\Onboarding\Domain\Entity\UserWhatsNewDismissal;
use App\Onboarding\Domain\Entity\WhatsNewRelease;
use App\Onboarding\Domain\Enum\WhatsNewItemKey;
use App\Onboarding\Infrastructure\Query\OnboardingOverviewQuery;
use App\Onboarding\Infrastructure\Repository\UserWhatsNewDismissalRepository;
use App\Onboarding\Infrastructure\Repository\UserWhatsNewItemClickRepository;
use App\Onboarding\Infrastructure\Repository\WhatsNewReleaseRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The "What's new for you" card in the admin overview (#2476). v0.3 is installed on 2026-11-01; the test environment
 * offers two-factor sign-in. Fixture:
 *
 * | Account | Created    | Roles, access                  | Display name | Opened                              | Hidden |
 * |---------|------------|--------------------------------|--------------|-------------------------------------|--------|
 * | ute     | 2026-10-01 | user                           | set          | display name (twice), settings      | yes    |
 * | volker  | 2026-10-15 | participant, owns a hospital   | –            | My Hospitals                        | no     |
 * | wilma   | 2026-10-20 | user                           | –            | –                                   | no     |
 * | xaver   | 2026-11-05 | user (after the release)       | –            | settings (row only, not reached)    | yes    |
 *
 * Reached: ute, volker, wilma = 3; at least one item opened: ute, volker = 2; hidden: ute = 1 (xaver is not reached).
 */
final class WhatsNewOverviewServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-11-22 10:00:00');
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $release = $entityManager->find(WhatsNewRelease::class, 'v0.3');
        if ($release instanceof WhatsNewRelease) {
            $release->setInstalledAt(new \DateTimeImmutable('2026-11-01 00:00:00'));
        } else {
            $entityManager->persist(new WhatsNewRelease('v0.3', new \DateTimeImmutable('2026-11-01 00:00:00')));
        }

        // Only v0.3 here: the migration of v0.4 installs it when the test database is built.
        $entityManager->getConnection()->executeStatement("DELETE FROM whats_new_release WHERE release_key <> 'v0.3'");
        $entityManager->flush();
    }

    public function testReachedOpenedAndHiddenWithClickRecords(): void
    {
        $this->fixture();

        $overview = $this->serviceRecordingClicksForEveryRelease()->forRelease($this->release());

        self::assertSame(3, $overview->reached);
        self::assertSame(2, $overview->openedAny);
        self::assertSame(1, $overview->dismissed);
        self::assertEqualsWithDelta(66.67, $overview->percentOfReached($overview->openedAny), 0.01);
        self::assertSame([
            'display_name' => [3, 1, 1],
            'my_hospitals' => [1, 1, null],
            'allocation_export' => [1, 0, null],
            'help_glossary' => [1, 0, null],
            'two_factor' => [3, 0, 0],
            'settings_overview' => [3, 1, null],
        ], $this->items($overview->items));
    }

    /**
     * v0.3 was shown before clicks were recorded: its clicks are "not recorded", the account state still counts.
     */
    public function testReleaseWithoutClickRecordsShowsNoClicks(): void
    {
        $this->fixture();

        $overview = self::getContainer()->get(WhatsNewOverviewService::class)->forRelease($this->release());

        self::assertSame(3, $overview->reached);
        self::assertNull($overview->openedAny);
        self::assertNull($overview->percentOfReached($overview->openedAny));
        self::assertSame(1, $overview->dismissed);
        self::assertSame([3, null, 1], $this->items($overview->items)['display_name']);
    }

    /**
     * ute's records of v0.3 on the detail page: reached, hidden, opened items with their first click; xaver was not
     * reached.
     */
    public function testRecordsOfOneAccount(): void
    {
        $this->fixture();
        $service = $this->serviceRecordingClicksForEveryRelease();

        [$ute] = $service->forUser($this->userId('ute'));
        self::assertSame(['v0.3', true, '2026-11-05 10:00', true], [$ute->releaseKey, $ute->reached, $ute->dismissedAt?->format('Y-m-d H:i'), $ute->clicksRecorded]);
        $items = [];
        foreach ($ute->items as $item) {
            $items[$item->key->value] = [$item->applies, $item->openedAt?->format('Y-m-d H:i'), $item->done];
        }

        self::assertSame([
            'display_name' => [true, '2026-11-02 10:00', true],
            'my_hospitals' => [false, null, null],
            'allocation_export' => [false, null, null],
            'help_glossary' => [false, null, null],
            'two_factor' => [true, null, false],
            'settings_overview' => [true, '2026-11-02 10:05', null],
        ], $items);

        [$xaver] = $service->forUser($this->userId('xaver'));
        self::assertFalse($xaver->reached);
        self::assertFalse(self::getContainer()->get(WhatsNewOverviewService::class)->forUser($this->userId('ute'))[0]->clicksRecorded);
        self::assertSame([], $service->forUser(987654));
    }

    private function userId(string $username): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM "user" WHERE username = ?', [$username]);
    }

    public function testInstalledReleasesAreListedNewestFirst(): void
    {
        $keys = array_map(
            static fn (WhatsNewRelease $release): string => $release->getReleaseKey(),
            self::getContainer()->get(WhatsNewOverviewService::class)->installedReleases(),
        );

        self::assertSame(['v0.3'], $keys);
    }

    /**
     * v0.4 (#2477), installed on 2026-12-15, records clicks from the start. olga owns a hospital without a rhythm and
     * opens the rhythm item through the card; rita's hospital has a rhythm; ute opens the privacy item.
     * Reached 3, opened 2; rhythm applies 2, opened 1, done 1; privacy applies 3, opened 1.
     */
    public function testClicksOnBothItemsOfV04AppearInTheOverview(): void
    {
        self::mockTime('2026-12-20 10:00:00');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new WhatsNewRelease('v0.4', new \DateTimeImmutable('2026-12-15 00:00:00')));
        $entityManager->flush();
        $olga = $this->user('olga', '2026-12-01 08:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $olga, 'createdBy' => $olga, 'submissionRhythm' => null]);
        $rita = $this->user('rita', '2026-12-02 08:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $rita, 'createdBy' => $rita, 'submissionRhythm' => SubmissionRhythm::Monthly]);
        $ute = $this->user('ute', '2026-10-01 08:00:00');
        $whatsNew = self::getContainer()->get(WhatsNewService::class);
        $whatsNew->open($olga, 'v0.4', 'submission_rhythm');
        $whatsNew->open($ute, 'v0.4', 'personal_data');

        $service = self::getContainer()->get(WhatsNewOverviewService::class);
        $releases = $service->installedReleases();
        $overview = $service->forRelease($releases[0]);

        self::assertSame(['v0.4', 'v0.3'], array_map(static fn (WhatsNewRelease $release): string => $release->getReleaseKey(), $releases));
        self::assertSame([3, 2, 0], [$overview->reached, $overview->openedAny, $overview->dismissed]);
        self::assertSame([
            'submission_rhythm' => [2, 1, 1],
            'personal_data' => [3, 1, null],
        ], $this->items($overview->items));
    }

    private function fixture(): void
    {
        $ute = $this->user('ute', '2026-10-01 08:00:00', ['displayName' => 'Ute Beispiel']);
        $volker = $this->user('volker', '2026-10-15 08:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $volker, 'createdBy' => $volker]);
        $this->user('wilma', '2026-10-20 08:00:00');
        $xaver = $this->user('xaver', '2026-11-05 08:00:00');

        $clicks = self::getContainer()->get(UserWhatsNewItemClickRepository::class);
        $clicks->recordOnce($ute, 'v0.3', WhatsNewItemKey::DisplayName, new \DateTimeImmutable('2026-11-02 10:00:00'));
        $clicks->recordOnce($ute, 'v0.3', WhatsNewItemKey::DisplayName, new \DateTimeImmutable('2026-11-03 10:00:00'));
        $clicks->recordOnce($ute, 'v0.3', WhatsNewItemKey::SettingsOverview, new \DateTimeImmutable('2026-11-02 10:05:00'));
        $clicks->recordOnce($volker, 'v0.3', WhatsNewItemKey::MyHospitals, new \DateTimeImmutable('2026-11-04 10:00:00'));
        $clicks->recordOnce($xaver, 'v0.3', WhatsNewItemKey::SettingsOverview, new \DateTimeImmutable('2026-11-06 10:00:00'));

        $dismissals = self::getContainer()->get(UserWhatsNewDismissalRepository::class);
        $dismissals->save(new UserWhatsNewDismissal($ute, 'v0.3', new \DateTimeImmutable('2026-11-05 10:00:00')));
        $dismissals->save(new UserWhatsNewDismissal($xaver, 'v0.3', new \DateTimeImmutable('2026-11-06 10:00:00')));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function user(string $username, string $createdAt, array $attributes = []): User
    {
        $user = UserFactory::createOne(['username' => $username] + $attributes);
        $user->setCreatedAt(new \DateTimeImmutable($createdAt));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $user;
    }

    private function release(): WhatsNewRelease
    {
        $release = self::getContainer()->get(WhatsNewReleaseRepository::class)->findOneByKey('v0.3');
        self::assertInstanceOf(WhatsNewRelease::class, $release);

        return $release;
    }

    private function serviceRecordingClicksForEveryRelease(): WhatsNewOverviewService
    {
        return new WhatsNewOverviewService(
            self::getContainer()->get(WhatsNewService::class),
            self::getContainer()->get(WhatsNewReleaseRepository::class),
            self::getContainer()->get(OnboardingOverviewQuery::class),
            [],
        );
    }

    /**
     * @param list<WhatsNewItemOverview> $items
     *
     * @return array<string, array{int, int|null, int|null}>
     */
    private function items(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            $rows[$item->key->value] = [$item->applies, $item->opened, $item->done];
        }

        return $rows;
    }
}
