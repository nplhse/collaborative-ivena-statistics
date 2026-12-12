<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Onboarding\Domain\Entity\UserOnboardingStep;
use App\Onboarding\Domain\Entity\UserWhatsNewDismissal;
use App\Onboarding\Domain\Entity\WhatsNewRelease;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Domain\Enum\WhatsNewItemKey;
use App\Onboarding\Infrastructure\Repository\UserWhatsNewItemClickRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Admin onboarding overview (#2476): access, menu, KPI cards, funnel, table filter and the What's new section. The
 * counting rules are covered by OnboardingOverviewServiceTest and WhatsNewOverviewServiceTest.
 *
 * Fixture: the administrator (created 2026-12-01, after v0.3; no hospital exists before the owner's, so with it step 1
 * is done) and the owner (created 2026-10-01, all five steps). Both are participants: 1 completed, 1 in progress.
 */
#[ResetDatabase]
final class OnboardingOverviewControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private const string URL = '/admin/users/onboarding';

    public function testParticipantsCannotOpenThePage(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_GET, self::URL);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheMenuLinksTheOverviewInsteadOfTheStepList(): void
    {
        $client = $this->adminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#main-menu a[href$="/admin/users/onboarding"]'));
        self::assertStringNotContainsString('UserOnboardingStep', (string) $client->getResponse()->getContent());
    }

    public function testKpisFunnelAndTable(): void
    {
        $client = $this->adminClient();
        $owner = $this->ownerWithAllSteps();

        $crawler = $client->request(Request::METHOD_GET, self::URL);

        self::assertResponseIsSuccessful();
        self::assertSame('1', trim($crawler->filter('[data-kpi-card="onboarding_completed"] [data-kpi-value]')->text()));
        self::assertSame('1', trim($crawler->filter('[data-kpi-card="onboarding_in_progress"] [data-kpi-value]')->text()));
        self::assertSame('0', trim($crawler->filter('[data-kpi-card="onboarding_not_started"] [data-kpi-value]')->text()));
        self::assertSelectorTextContains('[data-kpi-card="onboarding_completed"] [data-kpi-detail]', 'of 2 participants · 50 %');
        self::assertSelectorTextContains('[data-onboarding-step="request_clinic_access"] [data-onboarding-step-count]', '2 of 2 · 100 %');
        self::assertSelectorTextContains('[data-onboarding-step="verify_own_clinic"] [data-onboarding-step-count]', '1 of 2 · 50 %');
        self::assertSelectorTextContains(\sprintf('[data-onboarding-participant="%d"] [data-onboarding-progress]', $owner->getId()), '5/5');
        self::assertSelectorExists(\sprintf('[data-onboarding-participant="%d"] a[href$="/admin/users/onboarding/%d"]', $owner->getId(), $owner->getId()));

        $crawler = $client->request(Request::METHOD_GET, self::URL.'?status=in_progress');

        self::assertSame(['in_progress'], $crawler->filter('[data-onboarding-status]')->each(static fn ($row): string => (string) $row->attr('data-onboarding-status')));
        self::assertSelectorTextContains('[data-onboarding-current-step]', 'Review your hospitals');
    }

    public function testWhatsNewSectionShowsTheSelectedRelease(): void
    {
        $client = $this->adminClient();
        $owner = $this->ownerWithAllSteps();
        self::getContainer()->get(EntityManagerInterface::class)->persist(new UserWhatsNewDismissal($owner, 'v0.3', new \DateTimeImmutable('2026-11-05 10:00:00')));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::getContainer()->get(UserWhatsNewItemClickRepository::class)->recordOnce($owner, 'v0.3', WhatsNewItemKey::MyHospitals, new \DateTimeImmutable('2026-11-04 10:00:00'));

        $crawler = $client->request(Request::METHOD_GET, self::URL.'?release=v0.3');

        self::assertResponseIsSuccessful();
        // Only the owner is older than v0.3; the administrator registered after it.
        self::assertSame('1', trim($crawler->filter('[data-kpi-card="whats_new_reached"] [data-kpi-value]')->text()));
        self::assertSame('1', trim($crawler->filter('[data-kpi-card="whats_new_hidden"] [data-kpi-value]')->text()));
        // v0.3 was shown before clicks were recorded.
        self::assertSame('–', trim($crawler->filter('[data-kpi-card="whats_new_opened"] [data-kpi-value]')->text()));
        self::assertSelectorTextContains('[data-whats-new-item="my_hospitals"] [data-whats-new-opened]', 'not recorded');
        self::assertSelectorTextContains('[data-whats-new-item="display_name"] [data-whats-new-done]', '0');
    }

    /**
     * 22 participants with the administrator and the owner: 20 on page 1, 2 on page 2, as in the EasyAdmin lists.
     */
    public function testTheListIsPaginatedAndSearchable(): void
    {
        $client = $this->adminClient();
        $this->ownerWithAllSteps();
        for ($i = 1; $i <= 20; ++$i) {
            UserFactory::createOne(['username' => \sprintf('teilnehmer-%02d', $i), 'email' => \sprintf('t%02d@klinik.test', $i), 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        }

        $crawler = $client->request(Request::METHOD_GET, self::URL.'?sort=name&direction=asc');
        self::assertCount(20, $crawler->filter('[data-onboarding-participant]'));
        self::assertSelectorExists('.list-pagination a[href*="page=2"]');

        $crawler = $client->request(Request::METHOD_GET, self::URL.'?sort=name&direction=asc&page=2');
        self::assertCount(2, $crawler->filter('[data-onboarding-participant]'));

        $crawler = $client->request(Request::METHOD_GET, self::URL.'?query=t07@klinik');
        self::assertSame(['teilnehmer-07'], $crawler->filter('[data-onboarding-participant] td:first-child a')->each(static fn ($link): string => trim($link->text())));

        $crawler = $client->request(Request::METHOD_GET, self::URL.'?step=request_clinic_access');
        self::assertCount(20, $crawler->filter('[data-onboarding-participant]'), 'only the 20 without clinic access are at step 1');
    }

    public function testTheWhatsNewTabIsSelectedByTheQuery(): void
    {
        $client = $this->adminClient();

        $client->request(Request::METHOD_GET, self::URL.'?tab=whats-new');

        self::assertSelectorExists('#onboarding-whats-new.tab-pane.active');
        self::assertSelectorNotExists('#onboarding-progress.tab-pane.active');
        self::assertSelectorExists('a#tablist-onboarding-whats-new.active');
    }

    public function testTheDetailShowsStepsAndWhatsNewAndIsLinkedFromTheAccount(): void
    {
        $client = $this->adminClient();
        $owner = $this->ownerWithAllSteps();
        self::getContainer()->get(UserWhatsNewItemClickRepository::class)->recordOnce($owner, 'v0.3', WhatsNewItemKey::MyHospitals, new \DateTimeImmutable('2026-11-04 10:00:00'));

        $crawler = $client->request(Request::METHOD_GET, '/admin/user/'.$owner->getId());
        $link = $crawler->filter(\sprintf('a[href$="/admin/users/onboarding/%d"]', $owner->getId()));
        self::assertCount(1, $link, 'the account detail links the onboarding');

        $crawler = $client->click($link->link());

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['auto_done', 'done', 'done', 'done', 'done'],
            $crawler->filter('[data-onboarding-step-state]')->each(static fn ($row): string => (string) $row->attr('data-onboarding-step-state')),
        );
        self::assertSelectorTextContains('[data-testid="onboarding-detail-progress"]', '5/5');
        self::assertSelectorTextContains('[data-whats-new-release="v0.3"] [data-whats-new-item="my_hospitals"] [data-whats-new-opened-at]', 'not recorded');
    }

    public function testTheDetailOfAnUnknownAccountIsNotFound(): void
    {
        $client = $this->adminClient();

        $client->request(Request::METHOD_GET, self::URL.'/987654');

        self::assertResponseStatusCodeSame(404);
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        self::mockTime('2026-12-08 12:00:00');
        $this->installRelease();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin-onboarding']);
        $admin->setCreatedAt(new \DateTimeImmutable('2026-12-01 08:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($admin);

        return $client;
    }

    private function ownerWithAllSteps(): User
    {
        $owner = UserFactory::createOne(['username' => 'owner-onboarding', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $owner->setCreatedAt(new \DateTimeImmutable('2026-10-01 08:00:00'));
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([OnboardingStepKey::VerifyOwnClinic, OnboardingStepKey::StartFirstImport, OnboardingStepKey::ViewExploreData, OnboardingStepKey::ViewOverviewStatistics] as $step) {
            $entityManager->persist(new UserOnboardingStep($owner, $step, new \DateTimeImmutable('2026-11-02 09:00:00')));
        }

        $entityManager->flush();

        return $owner;
    }

    private function installRelease(): void
    {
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
}
