<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Integration\Application\WhatsNew;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Onboarding\Application\Dto\WhatsNewItemView;
use App\Onboarding\Application\WhatsNew\WhatsNewService;
use App\Onboarding\Domain\Entity\WhatsNewRelease;
use App\Onboarding\Domain\Enum\WhatsNewItemKey;
use App\Onboarding\Infrastructure\Repository\UserWhatsNewDismissalRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorSecretCipher;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The release v0.3 is installed on 2026-11-01 00:00; v0.4 and v0.5 are removed in setUp() and installed by the tests that
 * need them.
 */
final class WhatsNewServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string INSTALLED_AT = '2026-11-01 00:00:00';

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-11-22 10:00:00');
        self::bootKernel();
        $this->installRelease('v0.3', self::INSTALLED_AT);
        // The migrations install v0.4 and v0.5 when the test database is built; tests that need them install them.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement("DELETE FROM whats_new_release WHERE release_key IN ('v0.4', 'v0.5')");
    }

    public function testAccountOlderThanTheUpdateSeesTheCard(): void
    {
        $card = $this->service()->buildCardForUser($this->userCreatedAt('2026-10-31 23:59:59'));

        self::assertNotNull($card);
        self::assertSame('v0.3', $card->releaseKey);
        // The test environment has a two-factor key, so the two-factor item applies to an account without it.
        self::assertSame([WhatsNewItemKey::DisplayName, WhatsNewItemKey::TwoFactor, WhatsNewItemKey::SettingsOverview], $this->itemKeys($card->items));
    }

    /** @return iterable<string, array{string}> */
    public static function accountsNotOlderThanTheUpdate(): iterable
    {
        yield 'created at the update' => [self::INSTALLED_AT];
        yield 'created after the update' => ['2026-11-15 08:00:00'];
    }

    #[DataProvider('accountsNotOlderThanTheUpdate')]
    public function testAccountCreatedAtOrAfterTheUpdateDoesNotSeeTheCard(string $createdAt): void
    {
        $user = $this->userCreatedAt($createdAt);

        $card = $this->service()->buildCardForUser($user);

        self::assertNull($card);
    }

    /**
     * There is no time limit (#2488): users who sign in once a quarter or a year still see the card.
     */
    public function testCardIsStillShownLongAfterTheUpdate(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00');
        self::mockTime('2027-06-01 10:00:00');

        self::assertSame('v0.3', $this->service()->buildCardForUser($user)?->releaseKey);
    }

    /**
     * Only the newest installed release is shown (#2488): v0.4 is installed nine days after v0.3; hiding v0.4 does not
     * bring back v0.3, which the user never hid.
     */
    public function testHidingTheNewestReleaseDoesNotBringBackAnOlderOne(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00');
        $this->installRelease('v0.4', '2026-11-10 00:00:00');

        self::assertSame('v0.4', $this->service()->buildCardForUser($user)?->releaseKey);

        $this->service()->dismiss($user, 'v0.4');

        self::assertNull($this->service()->buildCardForUser($user));
    }

    public function testNoCardWithoutTheReleaseRow(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->remove($entityManager->find(WhatsNewRelease::class, 'v0.3'));
        $entityManager->flush();

        self::assertNull($this->service()->buildCardForUser($this->userCreatedAt('2026-01-01 00:00:00')));
    }

    public function testDismissedCardStaysHidden(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00');

        $this->service()->dismiss($user, 'v0.3');

        $card = $this->service()->buildCardForUser($user);

        self::assertNull($card);
        self::assertTrue(self::getContainer()->get(UserWhatsNewDismissalRepository::class)->hasDismissed($user, 'v0.3'));
    }

    public function testDismissingTwiceKeepsTheDismissal(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00');
        $this->service()->dismiss($user, 'v0.3');

        $this->service()->dismiss($user, 'v0.3');

        self::assertTrue(self::getContainer()->get(UserWhatsNewDismissalRepository::class)->hasDismissed($user, 'v0.3'));
    }

    public function testUnknownReleaseCannotBeDismissed(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->service()->dismiss($this->userCreatedAt('2026-01-01 00:00:00'), 'v9.9');
    }

    public function testDisplayNameItemNamesTheNameThatIsSet(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00', ['displayName' => 'Dr. Erika Muster']);

        $item = $this->service()->buildCardForUser($user)?->items[0];

        self::assertNotNull($item);
        self::assertSame('whats_new.items.display_name.set.title', $item->title->getMessage());
        self::assertSame(['name' => 'Dr. Erika Muster'], $item->title->getParameters());
        self::assertSame('/settings/account', $item->actionUrl);
    }

    public function testDisplayNameItemAsksForANameWhenThereIsNone(): void
    {
        $item = $this->service()->buildCardForUser($this->userCreatedAt('2026-01-01 00:00:00'))?->items[0];

        self::assertSame('whats_new.items.display_name.missing.title', $item?->title->getMessage());
    }

    /**
     * A hospital owner has clinic access and the export permission; as a participant they also get the glossary.
     */
    public function testHospitalOwnerSeesMyHospitalsExportAndGlossary(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $user]);

        $card = $this->service()->buildCardForUser($user);

        self::assertSame(
            [WhatsNewItemKey::DisplayName, WhatsNewItemKey::MyHospitals, WhatsNewItemKey::AllocationExport, WhatsNewItemKey::HelpGlossary, WhatsNewItemKey::TwoFactor, WhatsNewItemKey::SettingsOverview],
            $this->itemKeys($card->items ?? []),
        );
    }

    /**
     * A participant without a hospital gets the glossary but neither My Hospitals nor the export (#1642).
     */
    public function testParticipantWithoutHospitalGetsTheGlossaryButNoExport(): void
    {
        $card = $this->service()->buildCardForUser($this->userCreatedAt('2026-01-01 00:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        self::assertSame(
            [WhatsNewItemKey::DisplayName, WhatsNewItemKey::HelpGlossary, WhatsNewItemKey::TwoFactor, WhatsNewItemKey::SettingsOverview],
            $this->itemKeys($card->items ?? []),
        );
    }

    public function testTwoFactorItemDisappearsOnceItIsSetUp(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00');
        $user->enableTotpAuthentication(
            self::getContainer()->get(TwoFactorSecretCipher::class)->encrypt('JBSWY3DPEHPK3PXP'),
            'JBSWY3DPEHPK3PXP',
            [],
            new \DateTimeImmutable('2026-11-20 12:00:00'),
        );
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame(
            [WhatsNewItemKey::DisplayName, WhatsNewItemKey::SettingsOverview],
            $this->itemKeys($this->service()->buildCardForUser($user)->items ?? []),
        );
    }

    public function testOpeningAnItemIsRecordedOnceAndReturnsItsPage(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00');

        self::assertSame('/settings', $this->service()->open($user, 'v0.3', 'settings_overview'));
        self::mockTime('2026-11-23 09:00:00');
        self::assertSame('/settings', $this->service()->open($user, 'v0.3', 'settings_overview'));

        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT release_key, item_key, clicked_at FROM user_whats_new_item_click WHERE user_id = ?',
            [$user->getId()],
        );
        self::assertSame([['release_key' => 'v0.3', 'item_key' => 'settings_overview', 'clicked_at' => '2026-11-22 10:00:00']], $rows);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function itemsThatCannotBeOpened(): iterable
    {
        yield 'unknown item' => ['2026-01-01 00:00:00', 'v0.3', 'unknown'];
        yield 'unknown release' => ['2026-01-01 00:00:00', 'v9.9', 'settings_overview'];
        yield 'item that does not apply' => ['2026-01-01 00:00:00', 'v0.3', 'my_hospitals'];
        yield 'account created after the release' => ['2026-11-15 08:00:00', 'v0.3', 'settings_overview'];
    }

    #[DataProvider('itemsThatCannotBeOpened')]
    public function testOnlyItemsOfTheUsersCardCanBeOpened(string $createdAt, string $releaseKey, string $itemKey): void
    {
        $user = $this->userCreatedAt($createdAt);

        try {
            $this->service()->open($user, $releaseKey, $itemKey);
            self::fail('The item must not open.');
        } catch (NotFoundHttpException) {
        }

        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM user_whats_new_item_click WHERE user_id = ?', [$user->getId()]));
    }

    public function testAppliesAndDoneFollowTheAccount(): void
    {
        $user = $this->userCreatedAt('2026-01-01 00:00:00', ['displayName' => 'Erika']);

        self::assertTrue($this->service()->appliesTo($user, WhatsNewItemKey::TwoFactor));
        self::assertFalse($this->service()->isDone($user, WhatsNewItemKey::TwoFactor));
        self::assertTrue($this->service()->isDone($user, WhatsNewItemKey::DisplayName));
        self::assertNull($this->service()->isDone($user, WhatsNewItemKey::SettingsOverview));
        self::assertFalse($this->service()->appliesTo($user, WhatsNewItemKey::MyHospitals));
    }

    /**
     * v0.4 (#2477) is installed on 2026-12-15; now is 2026-12-20. An owner of one hospital without a rhythm is sent to
     * the hospital's participation page.
     */
    public function testOwnerWithoutRhythmSeesTheRhythmAndThePrivacyItem(): void
    {
        $this->installV04();
        $owner = $this->userCreatedAt('2026-12-01 00:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => null]);

        $card = $this->service()->buildCardForUser($owner);

        self::assertSame('v0.4', $card?->releaseKey);
        self::assertSame([WhatsNewItemKey::SubmissionRhythm, WhatsNewItemKey::PersonalData], $this->itemKeys($card->items));
        self::assertSame(\sprintf('/hospitals/%d/edit/participation', $hospital->getId()), $card->items[0]->actionUrl);
        self::assertSame('/settings/personal-data', $card->items[1]->actionUrl);
        self::assertFalse($this->service()->isDone($owner, WhatsNewItemKey::SubmissionRhythm));
    }

    public function testRhythmItemDisappearsOnceEveryOwnedHospitalHasARhythm(): void
    {
        $this->installV04();
        $owner = $this->userCreatedAt('2026-12-01 00:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => SubmissionRhythm::Monthly]);
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => SubmissionRhythm::Yearly]);

        $card = $this->service()->buildCardForUser($owner);

        self::assertSame([WhatsNewItemKey::PersonalData], $this->itemKeys($card->items ?? []));
        self::assertTrue($this->service()->appliesTo($owner, WhatsNewItemKey::SubmissionRhythm));
        self::assertTrue($this->service()->isDone($owner, WhatsNewItemKey::SubmissionRhythm));
    }

    public function testOwnerOfSeveralHospitalsIsSentToMyHospitals(): void
    {
        $this->installV04();
        $owner = $this->userCreatedAt('2026-12-01 00:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => SubmissionRhythm::Quarterly]);
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => null]);

        $card = $this->service()->buildCardForUser($owner);

        self::assertSame(WhatsNewItemKey::SubmissionRhythm, $card?->items[0]->key);
        self::assertSame('/hospitals', $card->items[0]->actionUrl);
    }

    public function testUserWithoutHospitalSeesOnlyThePrivacyItem(): void
    {
        $this->installV04();
        $user = $this->userCreatedAt('2026-12-01 00:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        $card = $this->service()->buildCardForUser($user);

        self::assertSame('v0.4', $card?->releaseKey);
        self::assertSame([WhatsNewItemKey::PersonalData], $this->itemKeys($card->items));
        self::assertFalse($this->service()->appliesTo($user, WhatsNewItemKey::SubmissionRhythm));
    }

    public function testAccountCreatedAfterTheV04RowSeesNoCard(): void
    {
        $this->installV04();
        $owner = $this->userCreatedAt('2026-12-16 08:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => null]);

        self::assertNull($this->service()->buildCardForUser($owner));
    }

    /**
     * v0.5 is installed on 2027-01-10; now is 2027-01-15. The owner has the statistics permission of the hospital.
     */
    public function testOwnerSeesEveryItemOfV05(): void
    {
        $this->installV05();
        $owner = $this->userCreatedAt('2026-12-01 00:00:00', ['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => null]);

        $card = $this->service()->buildCardForUser($owner);

        self::assertSame('v0.5', $card?->releaseKey);
        self::assertSame([WhatsNewItemKey::AllocationList, WhatsNewItemKey::OverviewClosures, WhatsNewItemKey::ExplorerMonths, WhatsNewItemKey::SubmissionRhythm], $this->itemKeys($card->items));
        self::assertSame('/explore/allocation', $card->items[0]->actionUrl);
        self::assertSame('/statistics/', $card->items[1]->actionUrl);
        self::assertSame('/statistics/analysis/explorer', $card->items[2]->actionUrl);
    }

    /** @return iterable<string, array{list<string>, list<WhatsNewItemKey>}> */
    public static function accountsWithoutHospital(): iterable
    {
        yield 'participant' => [['ROLE_USER', 'ROLE_PARTICIPANT'], [WhatsNewItemKey::AllocationList, WhatsNewItemKey::ExplorerMonths]];
        yield 'user without the participant role' => [['ROLE_USER'], [WhatsNewItemKey::ExplorerMonths]];
    }

    /**
     * @param list<string>          $roles
     * @param list<WhatsNewItemKey> $expected
     */
    #[DataProvider('accountsWithoutHospital')]
    public function testV05WithoutHospitalLeavesOutTheOverviewItem(array $roles, array $expected): void
    {
        $this->installV05();

        $card = $this->service()->buildCardForUser($this->userCreatedAt('2026-12-01 00:00:00', ['roles' => $roles]));

        self::assertSame($expected, $this->itemKeys($card->items ?? []));
    }

    private function installV05(): void
    {
        self::mockTime('2027-01-15 10:00:00');
        $this->installRelease('v0.5', '2027-01-10 00:00:00');
    }

    private function installV04(): void
    {
        self::mockTime('2026-12-20 10:00:00');
        $this->installRelease('v0.4', '2026-12-15 00:00:00');
    }

    private function service(): WhatsNewService
    {
        return self::getContainer()->get(WhatsNewService::class);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function userCreatedAt(string $createdAt, array $attributes = []): User
    {
        $user = UserFactory::createOne($attributes);
        $user->setCreatedAt(new \DateTimeImmutable($createdAt));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $user;
    }

    private function installRelease(string $releaseKey, string $installedAt): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $release = $entityManager->find(WhatsNewRelease::class, $releaseKey);
        if ($release instanceof WhatsNewRelease) {
            $release->setInstalledAt(new \DateTimeImmutable($installedAt));
        } else {
            $entityManager->persist(new WhatsNewRelease($releaseKey, new \DateTimeImmutable($installedAt)));
        }

        $entityManager->flush();
    }

    /**
     * @param list<WhatsNewItemView> $items
     *
     * @return list<WhatsNewItemKey>
     */
    private function itemKeys(array $items): array
    {
        return array_map(static fn (WhatsNewItemView $item): WhatsNewItemKey => $item->key, $items);
    }
}
