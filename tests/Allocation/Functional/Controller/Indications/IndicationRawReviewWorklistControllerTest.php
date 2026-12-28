<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Indications;

use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class IndicationRawReviewWorklistControllerTest extends WebTestCase
{
    public function testWorklistBelongsToTheToolsSection(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]));

        $client->request(Request::METHOD_GET, '/tools/indication-review');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#navbar-menu li.nav-item.active[data-testid="nav-tools"]');
        self::assertSelectorNotExists('[data-testid="sidebar-explore"]');
        self::assertSelectorExists('.breadcrumb a[href="/tools"]');
    }

    public function testPlainUserIsForbidden(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['roles' => [UserRole::USER]]);
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/tools/indication-review');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The occurrences count the allocations of all hospitals (#3292): only reviewers see the column.
     *
     * @param list<string> $roles
     */
    #[DataProvider('occurrenceReaders')]
    public function testOnlyReviewersSeeTheOccurrences(array $roles, int $expectedColumns): void
    {
        $client = self::createClient();
        IndicationRawFactory::createOne();
        $client->loginUser(UserFactory::createOne(['roles' => $roles]));

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review?sortBy=occurrence&orderBy=desc');

        self::assertResponseIsSuccessful();
        self::assertCount($expectedColumns, $crawler->filter('table thead th:contains("Occurrences")'));
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function occurrenceReaders(): iterable
    {
        yield 'participant' => [[UserRole::USER, UserRole::PARTICIPANT], 0];
        yield 'reviewer' => [[UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS], 1];
    }

    public function testStartingTheReviewIsThePrimaryHeaderAction(): void
    {
        // #2359: at most one primary action; with both permissions, "Start reviewing" is it.
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]));

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review');

        self::assertResponseIsSuccessful();
        $primary = $crawler->filter('.page-header__primary a.btn-primary');
        self::assertCount(1, $primary);
        self::assertSame('/tools/indication-review/start/reviewing', $primary->attr('href'));
        self::assertCount(1, $crawler->filter('.page-header__tools a.btn:not(.btn-primary)[href="/tools/indication-review/start/matching"]'));
    }

    /**
     * Progress above the worklist (#1402): of 5 raw indications, matched, not matchable and ignored are reviewed
     * (3); unreviewed and waiting for approval are open: 3 of 5, 60 %.
     */
    public function testTheWorklistShowsHowManyRawIndicationsAreReviewed(): void
    {
        $client = self::createClient();
        foreach ([IndicationRawReviewStatus::Unreviewed, IndicationRawReviewStatus::NeedsReview, IndicationRawReviewStatus::Matched, IndicationRawReviewStatus::NotMatchable, IndicationRawReviewStatus::Ignored] as $i => $status) {
            IndicationRawFactory::createOne(['code' => 900 + $i, 'name' => 'Progress '.$i, 'reviewStatus' => $status]);
        }
        $client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]));

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review');

        self::assertResponseIsSuccessful();
        $progress = $crawler->filter('[data-test="indication-review-progress"]');
        self::assertSame(['3', '5'], [$progress->attr('data-done'), $progress->attr('data-total')]);
        self::assertStringContainsString('3 of 5 raw indications reviewed', $progress->text());
        self::assertSame('60%', trim($progress->filter('[data-test="indication-review-progress-share"]')->text()));
    }

    /**
     * Failing mapping checks show as one compact line above the worklist, with the details folded away (#1402):
     * one raw indication marked matched without target and without reviewer trips one FAIL and one WARN check;
     * with a FAIL among them the line is red.
     */
    public function testFailingQualityChecksShowAsOneCompactLine(): void
    {
        $client = self::createClient();
        IndicationRawFactory::createOne(['code' => 950, 'name' => 'Broken', 'reviewStatus' => IndicationRawReviewStatus::Matched, 'target' => null]);
        $client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]));

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="catalog-quality-warnings"]'));
        $warnings = $crawler->filter('.alert-danger[data-testid="indication-review-quality-warnings"]');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('2 quality checks report problems', $warnings->filter('details > summary')->text());
        $items = $warnings->filter('[data-testid="indication-review-quality-warning"]');
        self::assertCount(2, $items);
        $texts = $items->each(static fn (Crawler $item): string => (string) preg_replace('/\s+/', ' ', $item->text()));
        self::assertStringStartsWith('FAIL Matched without target (1)', $texts[0]);
        self::assertStringStartsWith('WARN Matched without reviewed_by (legacy) (1)', $texts[1]);
    }

    public function testWorklistRendersSegmentTabsAndTheSearch(): void
    {
        $client = self::createClient();
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review');

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('ul.nav-tabs .nav-link')->count());
        self::assertGreaterThan(0, $crawler->filter('a.nav-link:contains("Open")')->count());
        self::assertGreaterThan(0, $crawler->filter('a.nav-link:contains("Unreviewed")')->count());
        self::assertCount(0, $crawler->filter('a.nav-link:contains("Most frequent")'));
        self::assertCount(0, $crawler->filter('.badge.text-decoration-none'));
        // The search submits itself.
        $searchForm = $crawler->filter('[data-controller~="autosubmit"]');
        self::assertCount(1, $searchForm->filter('input[type="search"]'));
        self::assertCount(0, $searchForm->filter('button[type="submit"]'));
    }

    #[DataProvider('startProvider')]
    public function testStartingOpensTheFirstItemOfTheSegment(string $start, IndicationRawReviewStatus $status, string $segment): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        IndicationRawFactory::createOne(['code' => 500, 'name' => 'Other status', 'reviewStatus' => IndicationRawReviewStatus::Ignored]);
        $raw = IndicationRawFactory::createOne([
            'code' => 502,
            'name' => 'First of the segment',
            'target' => IndicationNormalizedFactory::createOne(['code' => 502, 'name' => 'Review Norm']),
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => $status,
        ]);
        $client->loginUser($reviewer);

        $client->request(Request::METHOD_GET, '/tools/indication-review/start/'.$start);

        self::assertResponseRedirects(sprintf('/tools/indication-review/%s?segment=%s', $raw->getPublicIdString(), $segment));
    }

    /**
     * @return array<string, array{start: string, status: IndicationRawReviewStatus, segment: string}>
     */
    public static function startProvider(): array
    {
        return [
            'matching' => ['start' => 'matching', 'status' => IndicationRawReviewStatus::Unreviewed, 'segment' => 'unreviewed'],
            'reviewing' => ['start' => 'reviewing', 'status' => IndicationRawReviewStatus::NeedsReview, 'segment' => 'needs_review'],
        ];
    }

    public function testTheNameOpensTheDetailsAndTheActionTheReview(): void
    {
        $client = self::createClient();
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]);
        $raw = IndicationRawFactory::createOne(['code' => 701, 'name' => 'Card Me']);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review', ['segment' => 'unreviewed']);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="data-table-cards"].data-table-cards--md');
        $row = $crawler->filter('table.table tbody tr')->first();
        self::assertSame('Card Me', trim($row->filter('td.data-table-cell--primary')->text()));
        $action = $row->filter('[data-testid="data-table-row-action-review"]');
        self::assertSame('Review: Card Me', $action->attr('aria-label'));
        self::assertSame('/tools/indication-review/'.$raw->getPublicIdString().'?segment=unreviewed', $action->attr('href'));
        self::assertSame('/tools/indication-review/'.$raw->getPublicIdString().'/details?segment=unreviewed', $row->filter('td.data-table-cell--primary a')->attr('href'));
    }

    public function testARawIndicationWithoutANameHasATitleLink(): void
    {
        $client = self::createClient();
        $raw = IndicationRawFactory::createOne(['code' => 702, 'name' => '']);
        $client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]));

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review', ['segment' => 'unreviewed']);

        $title = $crawler->filter('table.table tbody td.data-table-cell--primary a');
        self::assertSame('Without name', $title->text());
        self::assertStringStartsWith('/tools/indication-review/'.$raw->getPublicIdString().'/details', (string) $title->attr('href'));
    }

    public function testLegacyTopOpenSegmentRedirectsToOpenView(): void
    {
        $client = self::createClient();
        $admin = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::ADMIN]]);
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review', ['segment' => 'top_open']);

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('a.nav-link.active:contains("Open")')->count());
    }

    public function testStartMatchingWithEmptyQueueRedirectsToWorklist(): void
    {
        $client = self::createClient();
        $reviewer = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS],
        ]);
        $client->loginUser($reviewer);

        $client->request(Request::METHOD_GET, '/tools/indication-review/start/matching');

        self::assertResponseRedirects('/tools/indication-review?segment=unreviewed');
    }
}
