<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Indications;

use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\Tests\Support\Translation\AssertsNoMissingTranslations;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The review page and its form actions (#1348). What each action changes is tested in IndicationRawReviewServiceTest,
 * which other steps are shown in IndicationRawReviewActivitiesTest.
 */
#[ResetDatabase]
final class ReviewIndicationRawControllerTest extends WebTestCase
{
    use AssertsNoMissingTranslations;

    public function testParticipantCanViewButCannotPropose(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]);
        $raw = IndicationRawFactory::createOne();
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#navbar-menu li.nav-item.active[data-testid="nav-tools"]');
        self::assertSelectorNotExists('[data-testid="sidebar-explore"]');
        self::assertSelectorExists('.breadcrumb a[href="/tools"]');
        self::assertSelectorExists('.breadcrumb a[href="/tools/indication-review"]');
    }

    public function testProposeMatchSetsNeedsReview(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $normalized = IndicationNormalizedFactory::createOne(['code' => 111, 'name' => 'Test Norm']);
        $raw = IndicationRawFactory::createOne(['code' => 111, 'name' => 'Test Raw']);
        $client->loginUser($user);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Propose match')->form();
        $form['indication_raw_review[target_label]'] = 'Test Norm (111)';
        $form['indication_raw_review[target]'] = (string) $normalized->getId();
        $client->submit($form);

        /** @var IndicationRawRepository $repo */
        $repo = self::getContainer()->get(IndicationRawRepository::class);
        $reloaded = $repo->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::NeedsReview, $reloaded->getReviewStatus());
    }

    public function testDecisionContinuesWithTheNextOpenItem(): void
    {
        $client = self::createClient();
        $admin = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS, UserRole::ADMIN],
        ]);
        $current = IndicationRawFactory::createOne([
            'code' => 551,
            'name' => 'Current Raw',
            'createdAt' => new \DateTimeImmutable('2026-01-01'),
        ]);
        $next = IndicationRawFactory::createOne([
            'code' => 552,
            'name' => 'Next Raw',
            'createdAt' => new \DateTimeImmutable('2026-01-02'),
        ]);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $current->getPublicIdString()));
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Ignore')->form());

        self::assertResponseStatusCodeSame(302);
        self::assertStringStartsWith(
            sprintf('/tools/indication-review/%s?', $next->getPublicIdString()),
            (string) $client->getResponse()->headers->get('Location'),
        );
    }

    public function testApproveMatchByOtherReviewer(): void
    {
        $client = self::createClient();
        $proposer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
            'displayName' => 'Petra Proposer',
        ]);
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $normalized = IndicationNormalizedFactory::createOne(['code' => 222, 'name' => 'Approve Norm']);
        $raw = IndicationRawFactory::createOne([
            'code' => 222,
            'name' => 'Approve Raw',
            'target' => $normalized,
            'firstMatchedBy' => $proposer,
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $client->loginUser($reviewer);
        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        self::assertResponseIsSuccessful();
        // The proposer is named by display name with an inline avatar (#1240).
        self::assertStringContainsString('Petra Proposer', $crawler->filter('dl')->text());
        self::assertSame('PP', trim($crawler->filter('dl .avatar.avatar-inline')->text()));
        $form = $crawler->selectButton('Accept')->form();
        $client->submit($form);

        /** @var IndicationRawRepository $repo */
        $repo = self::getContainer()->get(IndicationRawRepository::class);
        $reloaded = $repo->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::Matched, $reloaded->getReviewStatus());
    }

    /**
     * A second reviewer must not swap the proposed target by posting another id with any button (#1868).
     */
    #[DataProvider('tamperedTargetProvider')]
    public function testAPostedTargetDoesNotReplaceTheProposal(string $button): void
    {
        $client = self::createClient();
        $reviewerRoles = [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS];
        $proposed = IndicationNormalizedFactory::createOne(['code' => 223, 'name' => 'Proposed Norm']);
        $swapped = IndicationNormalizedFactory::createOne(['code' => 224, 'name' => 'Swapped Norm']);
        $raw = IndicationRawFactory::createOne([
            'code' => 223,
            'name' => 'Swap Raw',
            'target' => $proposed,
            'firstMatchedBy' => UserFactory::createOne(['roles' => $reviewerRoles]),
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);
        $client->loginUser(UserFactory::createOne(['roles' => $reviewerRoles]));

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        self::assertResponseIsSuccessful();
        // The proposal is shown read-only (D1 of #1868).
        self::assertSelectorExists('input[name="indication_raw_review[target_label]"][disabled]');
        $form = $crawler->selectButton($button)->form();
        $form['indication_raw_review[target]'] = (string) $swapped->getId();
        $client->submit($form);

        $reloaded = self::getContainer()->get(IndicationRawRepository::class)->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(
            [IndicationRawReviewStatus::NeedsReview, $proposed->getId(), $proposed->getId()],
            [$reloaded->getReviewStatus(), $reloaded->getTarget()?->getId(), $reloaded->getNormalized()?->getId()],
        );
    }

    /**
     * @return array<string, array{button: string}>
     */
    public static function tamperedTargetProvider(): array
    {
        return [
            'accept' => ['button' => 'indication_raw_review_approve'],
            'save comment' => ['button' => 'indication_raw_review_saveComment'],
            'propose (hidden button)' => ['button' => 'indication_raw_review_propose'],
        ];
    }

    public function testAdminCanMatchAndApproveInOneStep(): void
    {
        $client = self::createClient();
        $admin = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS, UserRole::ADMIN],
        ]);
        $normalized = IndicationNormalizedFactory::createOne(['code' => 333, 'name' => 'Fast Norm']);
        $raw = IndicationRawFactory::createOne(['code' => 333, 'name' => 'Fast Raw']);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Match and approve')->form();
        $form['indication_raw_review[target_label]'] = 'Fast Norm (333)';
        $form['indication_raw_review[target]'] = (string) $normalized->getId();
        $client->submit($form);

        /** @var IndicationRawRepository $repo */
        $repo = self::getContainer()->get(IndicationRawRepository::class);
        $reloaded = $repo->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::Matched, $reloaded->getReviewStatus());
    }

    public function testAReviewerProposesACorrectionOfAnApprovedMatch(): void
    {
        $client = self::createClient();
        $raw = IndicationRawFactory::createOne([
            'code' => 334,
            'name' => 'Matched Raw',
            'target' => IndicationNormalizedFactory::createOne(['code' => 334, 'name' => 'Old Norm']),
            'reviewStatus' => IndicationRawReviewStatus::Matched,
        ]);
        $new = IndicationNormalizedFactory::createOne(['code' => 335, 'name' => 'New Norm']);
        $client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS]]));

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        self::assertStringContainsString('Approved match', $crawler->filter('[data-test="indication-review-candidate"]')->first()->text());
        $form = $crawler->selectButton('Propose correction')->form();
        $form['indication_raw_review[target_label]'] = 'New Norm (335)';
        $form['indication_raw_review[target]'] = (string) $new->getId();
        $client->submit($form);
        $client->followRedirect();

        self::assertSelectorTextContains('[data-testid="indication-review-pending-correction"]', 'The approved match Old Norm (334) applies until another person approves the correction.');
        self::assertSelectorTextContains('[data-test="indication-review-candidate"]', 'New Norm (335)');
        self::assertSelectorTextNotContains('body', 'four-eyes principle', 'one notice is enough');
    }

    public function testANotMatchableItemOffersReopening(): void
    {
        $client = self::createClient();
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]);
        $raw = IndicationRawFactory::createOne([
            'code' => 555,
            'name' => 'Closed Raw',
            'reviewStatus' => IndicationRawReviewStatus::NotMatchable,
        ]);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, sprintf(
            '/tools/indication-review/%s?segment=not_matchable',
            $raw->getPublicIdString(),
        ));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="page-header-more-secondary"] button[name="indication_raw_review[reopen]"]'));
    }

    public function testRejectMatchResetsToUnreviewed(): void
    {
        $client = self::createClient();
        $proposer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $normalized = IndicationNormalizedFactory::createOne(['code' => 556, 'name' => 'Reject Norm']);
        $raw = IndicationRawFactory::createOne([
            'code' => 556,
            'name' => 'Reject Raw',
            'target' => $normalized,
            'firstMatchedBy' => $proposer,
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);

        $client->loginUser($reviewer);
        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        $client->submit($crawler->selectButton('Reject match')->form());

        /** @var IndicationRawRepository $repo */
        $repo = self::getContainer()->get(IndicationRawRepository::class);
        $reloaded = $repo->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::Unreviewed, $reloaded->getReviewStatus());
    }

    /**
     * @param list<string> $shown
     * @param list<string> $hidden
     */
    #[DataProvider('proposalActionsProvider')]
    public function testAProposalOffersTheActionsOfTheViewersRole(bool $admin, array $shown, array $hidden): void
    {
        $client = self::createClient();
        $proposer = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS]]);
        $viewerRoles = [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS];
        $viewer = UserFactory::createOne(['roles' => $admin ? [...$viewerRoles, UserRole::ADMIN] : $viewerRoles]);
        $raw = IndicationRawFactory::createOne([
            'code' => 444,
            'name' => 'Review Raw',
            'target' => IndicationNormalizedFactory::createOne(['code' => 444, 'name' => 'Review Norm']),
            'firstMatchedBy' => $proposer,
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);
        $client->loginUser($viewer);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Indication: Review Raw (444)', $crawler->filter('h1.page-title')->text());
        // The right column lists the proposed target first, marked and selected (#1402).
        $candidate = $crawler->filter('[data-test="indication-review-candidates"] [data-test="indication-review-candidate"]')->first();
        self::assertStringContainsString('Review Norm (444)', $candidate->text());
        self::assertStringContainsString('Proposed target', $candidate->text());
        self::assertNotNull($candidate->filter('input')->attr('checked'));
        $buttons = $crawler->filter('#indication-review-actions button')->each(static fn (Crawler $button): string => trim($button->text()));
        self::assertSame([], array_values(array_diff($shown, $buttons)), 'shown');
        // Ignore in grey, the rejecting decisions in red, approving in green on the right (#1402).
        self::assertSame(
            ['btn-outline-secondary', 'btn-outline-danger', 'btn-outline-danger', 'btn-success'],
            $crawler->filter('#indication-review-actions button')->each(static fn (Crawler $button): string => (string) preg_replace('/^btn (\S+).*$/', '$1', (string) $button->attr('class'))),
        );
        self::assertSame([], array_values(array_intersect($hidden, $buttons)), 'hidden');
    }

    /**
     * @return array<string, array{admin: bool, shown: list<string>, hidden: list<string>}>
     */
    public static function proposalActionsProvider(): array
    {
        return [
            'reviewer' => ['admin' => false, 'shown' => ['Accept'], 'hidden' => ['Propose match']],
            'admin' => ['admin' => true, 'shown' => ['Approve match'], 'hidden' => ['Accept', 'Match and approve']],
        ];
    }

    public function testNotMatchableClosesTheItem(): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $raw = IndicationRawFactory::createOne(['code' => 558, 'name' => 'NM Raw']);
        $client->loginUser($reviewer);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        $client->submit($crawler->selectButton('Not matchable')->form());

        $reloaded = self::getContainer()->get(IndicationRawRepository::class)->find($raw->getId());
        self::assertSame(IndicationRawReviewStatus::NotMatchable, $reloaded?->getReviewStatus());
    }

    public function testReopenIgnoredRawReturnsToUnreviewed(): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $raw = IndicationRawFactory::createOne([
            'code' => 559,
            'name' => 'Ignored Raw',
            'reviewStatus' => IndicationRawReviewStatus::Ignored,
        ]);
        $client->loginUser($reviewer);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        // Reopening sits in the page header's "More" menu; "skip" sits left in the decision bar (#1402).
        self::assertCount(1, $crawler->filter('#indication-review-actions [data-test="indication-review-skip"]'));
        self::assertCount(1, $crawler->filter('[data-testid="page-header-more-secondary"] button[name="indication_raw_review[reopen]"]'));
        $client->submit($crawler->selectButton('Reopen for review')->form());

        /** @var IndicationRawRepository $repo */
        $repo = self::getContainer()->get(IndicationRawRepository::class);
        $reloaded = $repo->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame(IndicationRawReviewStatus::Unreviewed, $reloaded->getReviewStatus());
    }

    public function testSaveCommentPersistsComment(): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $raw = IndicationRawFactory::createOne(['code' => 560, 'name' => 'Comment Raw']);
        $client->loginUser($reviewer);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        $form = $crawler->selectButton('Save comment')->form();
        $form['indication_raw_review[reviewComment]'] = 'Needs second opinion';
        $client->submit($form);

        /** @var IndicationRawRepository $repo */
        $repo = self::getContainer()->get(IndicationRawRepository::class);
        $reloaded = $repo->find($raw->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Needs second opinion', $reloaded->getReviewComment());
    }

    public function testSkipRedirectsToNextOpenItem(): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $first = IndicationRawFactory::createOne([
            'code' => 561,
            'name' => 'First Skip Raw',
            'createdAt' => new \DateTimeImmutable('2026-01-01'),
        ]);
        $second = IndicationRawFactory::createOne([
            'code' => 562,
            'name' => 'Second Skip Raw',
            'createdAt' => new \DateTimeImmutable('2026-01-02'),
        ]);
        $client->loginUser($reviewer);

        $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s/skip', $first->getPublicIdString()));

        self::assertResponseStatusCodeSame(302);
        self::assertStringContainsString(
            sprintf('/tools/indication-review/%s', $second->getPublicIdString()),
            (string) $client->getResponse()->headers->get('Location'),
        );
    }

    public function testSkipWithNoNextRedirectsToWorklist(): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $raw = IndicationRawFactory::createOne(['code' => 563, 'name' => 'Only Raw']);
        $client->loginUser($reviewer);

        $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s/skip', $raw->getPublicIdString()));

        self::assertResponseStatusCodeSame(302);
        self::assertStringContainsString(
            '/tools/indication-review?segment=open',
            (string) $client->getResponse()->headers->get('Location'),
        );
    }

    /**
     * Two tabs: the item is decided in the first, then approved again in the second (#1983). The flash explains it in
     * the reader's language instead of showing the internal English exception message.
     */
    public function testApprovingAnItemDecidedMeanwhileShowsATranslatedFlash(): void
    {
        $client = self::createClient();
        $reviewerRoles = [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS];
        $raw = IndicationRawFactory::createOne([
            'code' => 565,
            'name' => 'Decided Meanwhile Raw',
            'target' => IndicationNormalizedFactory::createOne(['code' => 565, 'name' => 'Decided Norm']),
            'firstMatchedBy' => UserFactory::createOne(['roles' => $reviewerRoles]),
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);
        $client->loginUser(UserFactory::createOne(['roles' => $reviewerRoles]));
        $client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'de');
        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        $form = $crawler->selectButton('indication_raw_review_approve')->form();
        $decided = self::getContainer()->get(IndicationRawRepository::class)->find($raw->getId());
        self::assertNotNull($decided);
        $decided->setReviewStatus(IndicationRawReviewStatus::Matched);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $client->submit($form);

        self::assertResponseStatusCodeSame(302);
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Diese Indikation wartet nicht mehr auf Freigabe.');
    }

    /**
     * The form renders buttons the viewer is not offered hidden; their labels are in the allocation domain, the field
     * labels in messages (#2088). Nothing on the page may be missing in German.
     */
    public function testTheReviewPageHasNoMissingTranslationsInGerman(): void
    {
        $client = self::createClient();
        $reviewerRoles = [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS];
        $raw = IndicationRawFactory::createOne([
            'code' => 566,
            'name' => 'Translated Raw',
            'target' => IndicationNormalizedFactory::createOne(['code' => 566, 'name' => 'Translated Norm']),
            'firstMatchedBy' => UserFactory::createOne(['roles' => $reviewerRoles]),
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => IndicationRawReviewStatus::NeedsReview,
        ]);
        $client->loginUser(UserFactory::createOne(['roles' => $reviewerRoles]));
        $client->enableProfiler();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()), server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        self::assertResponseIsSuccessful();
        $this->assertNoMissingTranslations($client->getProfile());
        self::assertSame('Match vorschlagen', trim($crawler->filter('.d-none button[name="indication_raw_review[propose]"]')->text()));
    }

    public function testProposeWithoutTargetShowsFlashAndStaysOnPage(): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $raw = IndicationRawFactory::createOne(['code' => 564, 'name' => 'No Target Raw']);
        $client->loginUser($reviewer);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));
        $client->submit($crawler->selectButton('Propose match')->form());

        self::assertResponseStatusCodeSame(302);
        $client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Please select a normalized indication.');
    }
}
