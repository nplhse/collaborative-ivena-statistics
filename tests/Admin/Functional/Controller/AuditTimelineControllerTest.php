<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Admin\Application\Audit\AuditTimelineCursor;
use App\Admin\Application\Audit\AuditTimelineService;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The pages of the audit timeline (#955, ADR 025): wiring, access, filters in links and forms, and what only the
 * templates do. Paging, stacking, grouping and the filters themselves are tested in AuditTimelineServiceTest,
 * AuditTimelineAssemblerTest, AuditActivityGrouperTest and AuditTimelineQueryTest.
 */
#[ResetDatabase]
final class AuditTimelineControllerTest extends WebTestCase
{
    use Factories;

    /**
     * @return iterable<string, array{string}>
     */
    public static function routes(): iterable
    {
        yield 'timeline' => ['/admin/audit'];
        yield 'request' => ['/admin/audit/requests/r1'];
        yield 'entry' => ['/admin/audit/entries/1'];
        yield 'entry details' => ['/admin/audit/entries/1/details'];
        yield 'new count' => ['/admin/audit/new-count?since=x'];
        yield 'legacy table' => ['/admin/audit-log'];
        yield 'legacy entry' => ['/admin/audit-log/1'];
    }

    #[DataProvider('routes')]
    public function testAnonymousVisitorIsSentToLogin(string $url): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, $url);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    #[DataProvider('routes')]
    public function testUserWithoutAdminRoleIsForbidden(string $url): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asParticipant()->create());
        $client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(403);
    }

    public function testShowsSingleEntriesAndRequestStacks(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', 'user.admin.updated');
        $this->insert('2026-11-13 09:00:00', 'r1', 'http');
        $this->insert('2026-11-13 09:00:05', 'r1', 'messenger');
        $this->insert('2026-11-13 10:00:00', 'r2', 'cli');

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-audit-stack="r1"]'));
        self::assertStringContainsString('user.admin.updated', $crawler->filter('[data-audit-stack="r1"] summary')->text());
        self::assertStringContainsString('3 entries', $crawler->filter('[data-audit-stack="r1"] summary')->text());
        self::assertStringContainsString('Background jobs started by this request', $crawler->filter('[data-audit-stack="r1"]')->text());
        self::assertCount(4, $crawler->filter('[data-audit-entry]'), 'every entry stays visible');
        self::assertCount(0, $crawler->filter('[data-audit-partial]'));
        self::assertCount(0, $crawler->filter('[data-audit-older]'));
    }

    public function testAStackCutByThePageSizeSaysItIsIncomplete(): void
    {
        $client = $this->adminClient();
        $this->bigRequest();

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(\sprintf('%d of %d entries on this page', AuditTimelineService::PAGE_SIZE, AuditTimelineService::PAGE_SIZE + 2), $crawler->filter('[data-audit-partial]')->text());
    }

    public function testTheOlderPageContinuesTheCutStack(): void
    {
        $client = $this->adminClient();
        $this->bigRequest();
        $older = $client->request(Request::METHOD_GET, '/admin/audit')->filter('[data-audit-older]')->link();

        $crawler = $client->click($older);

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-audit-entry]'));
        self::assertStringContainsString(\sprintf('2 of %d entries on this page', AuditTimelineService::PAGE_SIZE + 2), $crawler->filter('[data-audit-partial]')->text());
    }

    public function testFilterIsShownAndKeptInRequestLink(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', 'user.admin.updated');
        $this->insert('2026-11-13 09:00:01', 'r1', 'messenger');

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit?origin=http&bogus=1');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Origin: Web', $crawler->filter('[data-audit-active-filters]')->text());
        self::assertStringContainsString('1 of 2 entries on this page', $crawler->filter('[data-audit-stack="r1"]')->text());
        self::assertStringContainsString('1 of 2 entries match the filter', $crawler->filter('[data-audit-stack="r1"]')->text());
        self::assertStringContainsString('origin=http', (string) $crawler->filter('[data-audit-stack="r1"] a')->last()->attr('href'));
    }

    public function testTheFilterFormOffersValuesFromTheLogAndKeepsTheCurrentFilter(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', 'user.admin.updated');
        $this->insert('2026-11-13 09:00:01', 'r2', 'cli', 'import.run.failed');

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit?intent=import.run.failed&from=2026-11-13T08:00');

        self::assertResponseIsSuccessful();
        $form = $crawler->filter('[data-audit-filter]');
        self::assertNotNull($form->attr('open'), 'open while a filter is active');
        self::assertSame(['', 'import.run.failed', 'user.admin.updated'], $form->filter('select[name="intent"] option')->each(static fn ($o): string => (string) $o->attr('value')));
        self::assertSame('import.run.failed', $form->filter('select[name="intent"] option[selected]')->attr('value'));
        self::assertSame('2026-11-13T08:00', $form->filter('input[name="from"]')->attr('value'));
        self::assertSame(
            ['' => 'Any', 'App\\Example\\Thing' => 'Thing'],
            array_combine(
                $form->filter('select[name="entity"] option')->each(static fn ($o): string => (string) $o->attr('value')),
                $form->filter('select[name="entity"] option')->each(static fn ($o): string => $o->text()),
            ),
            'class names are offered by their short name',
        );
        self::assertCount(1, $form->filter('select[name="actor"] option[value="none"]'));
    }

    public function testSubmittingTheFilterFormAddsToTheCurrentFilter(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', 'import.run.failed');
        $this->insert('2026-11-13 09:00:01', 'r2', 'cli', 'import.run.failed');
        $form = $client->request(Request::METHOD_GET, '/admin/audit?intent=import.run.failed')->filter('[data-audit-filter] form')->form(['origin' => 'cli']);

        $crawler = $client->submit($form);

        self::assertResponseIsSuccessful();
        self::assertSame('Origin: Console', $crawler->filter('[data-audit-filter-chip="origin"]')->text());
        self::assertSame('Intent: import.run.failed', $crawler->filter('[data-audit-filter-chip="intent"]')->text());
        self::assertStringContainsString('origin=cli', $client->getRequest()->getUri());
        self::assertCount(1, $crawler->filter('[data-audit-entry]'));
    }

    public function testFilteredRequestViewMarksEntriesThatOnlyGiveContext(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', 'user.admin.updated');
        $this->insert('2026-11-13 09:00:01', 'r1', 'messenger');

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit/requests/r1?origin=http');

        self::assertResponseIsSuccessful();
        self::assertSame(['false', 'true'], $crawler->filter('[data-audit-entry]')->each(static fn ($e): string => (string) $e->attr('data-audit-context')));
        self::assertStringContainsString('Context', $crawler->filter('[data-audit-context="true"]')->text());
        self::assertStringContainsString('ea-audit-context', (string) $crawler->filter('[data-audit-context="true"]')->attr('class'));
    }

    public function testActorViewGroupsBySessionAndMarksInferredPeriods(): void
    {
        $client = $this->adminClient();
        $actor = (int) $this->connection()->fetchOne('SELECT MAX(id) FROM "user"');
        // newest first: session S (2 entries), then two entries without session 10 min apart, then one 2 h earlier
        $this->insert('2026-11-13 12:00:00', 'r4', 'http', null, $actor, '0193a4b2-6f1e-4c55-9d3e-00000000000a');
        $this->insert('2026-11-13 11:55:00', 'r3', 'http', null, $actor, '0193a4b2-6f1e-4c55-9d3e-00000000000a');
        $this->insert('2026-11-13 10:10:00', 'r2', 'http', null, $actor);
        $this->insert('2026-11-13 10:00:00', 'r1', 'http', null, $actor);
        $this->insert('2026-11-13 08:00:00', 'r0', 'http', null, $actor);

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit?actor='.$actor);

        self::assertResponseIsSuccessful();
        self::assertSame(['session', 'inferred', 'inferred'], $crawler->filter('[data-audit-band]')->each(static fn ($b): string => (string) $b->attr('data-audit-band')));
        self::assertSame([2, 2, 1], $crawler->filter('[data-audit-band]')->each(static fn ($b): int => $b->filter('[data-audit-entry]')->count()));
        self::assertStringContainsString('Inferred activity period', $crawler->filter('[data-audit-band="inferred"]')->first()->text());
        self::assertStringContainsString('estimated', $crawler->filter('[data-audit-band="inferred"]')->first()->text());
        self::assertSame('/admin/audit?session=0193a4b2-6f1e-4c55-9d3e-00000000000a', $crawler->filter('[data-audit-band="session"] .ea-audit-band-header a')->attr('href'));
    }

    public function testActorIsShownByDisplayNameWithTheUsernameAsTitle(): void
    {
        $client = $this->adminClient();
        $actor = (int) UserFactory::createOne(['username' => 'audit-actor', 'displayName' => 'Audrey Audit'])->getId();
        $this->connection()->executeStatement('DELETE FROM audit_log');
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', null, $actor);

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit?actor='.$actor);

        self::assertResponseIsSuccessful();
        $name = $crawler->filter('[data-audit-entry] .ea-audit-actor');
        self::assertSame('Audrey Audit', trim($name->text()));
        self::assertSame('@audit-actor', $name->attr('title'));
        self::assertSame('Audrey Audit (@audit-actor)', trim($crawler->filter('select[name="actor"] option[value="'.$actor.'"]')->text()));
        self::assertStringContainsString('Audrey Audit (@audit-actor)', $crawler->filter('[data-audit-active-filters]')->text());
    }

    public function testTheEntryDetailsNameTheActorWithTheUsername(): void
    {
        $client = $this->adminClient();
        $actor = (int) UserFactory::createOne(['username' => 'audit-actor', 'displayName' => 'Audrey Audit'])->getId();
        $this->connection()->executeStatement('DELETE FROM audit_log');
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', null, $actor);

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit/entries/'.$this->lastEntryId().'/details');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Audrey Audit (@audit-actor)', $crawler->text());
    }

    public function testTheFirstPageWatchesForNewEntriesWithItsFilter(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http');

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit?origin=http');

        self::assertStringContainsString('origin=http', (string) $crawler->filter('[data-controller="audit-new-entries"]')->attr('data-audit-new-entries-url-value'));
    }

    public function testTheNewCountReportsMatchingEntriesWrittenAfterThePageWasLoaded(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http');
        $url = (string) $client->request(Request::METHOD_GET, '/admin/audit?origin=http')->filter('[data-controller="audit-new-entries"]')->attr('data-audit-new-entries-url-value');
        $this->insert('2026-11-13 09:05:00', 'r3', 'http');
        $this->insert('2026-11-13 09:05:00', 'r4', 'cli');

        $client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        self::assertSame(['count' => 1, 'more' => false], json_decode((string) $client->getResponse()->getContent(), true));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheNewCountRejectsAnInvalidCursor(): void
    {
        $client = $this->adminClient();

        $client->request(Request::METHOD_GET, '/admin/audit/new-count?since=garbage');

        self::assertResponseStatusCodeSame(400);
    }

    public function testOlderPagesDoNotWatchForNewEntries(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http');
        $after = new AuditTimelineCursor(new \DateTimeImmutable('2026-11-13 09:00:01'), 999999999)->encode();

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit?after='.$after);

        self::assertCount(0, $crawler->filter('[data-controller="audit-new-entries"]'));
    }

    public function testTheRequestViewListsAllEntriesWithoutContextMarks(): void
    {
        $client = $this->adminClient();
        $this->insert('2026-11-13 09:00:00', 'r1', 'http');
        $this->insert('2026-11-13 09:00:01', 'r1', 'messenger');

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit/requests/r1');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-audit-entry]'));
        self::assertCount(0, $crawler->filter('[data-audit-context="true"]'), 'without filter every entry matches');
        self::assertCount(0, $crawler->filter('[data-audit-limit]'));
        self::assertCount(1, $crawler->filter('link[rel="stylesheet"][href*="admin-kpi"]'), 'admin-kpi.css comes only from the asset-mapper entry (#1236)');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownPages(): iterable
    {
        yield 'request' => ['/admin/audit/requests/unknown'];
        yield 'entry' => ['/admin/audit/entries/999999999'];
        yield 'entry details' => ['/admin/audit/entries/999999999/details'];
    }

    #[DataProvider('unknownPages')]
    public function testAnUnknownRequestOrEntryIsNotFound(string $url): void
    {
        $client = $this->adminClient();

        $client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function legacyLinks(): iterable
    {
        yield 'table with filters' => ['/admin/audit-log?filters[metadata][comparison]=like&filters[metadata][value]=x', '/admin/audit'];
        yield 'entry' => ['/admin/audit-log/42', '/admin/audit/entries/42'];
    }

    #[DataProvider('legacyLinks')]
    public function testOldAuditTableLinksRedirectPermanentlyToTheTimeline(string $url, string $target): void
    {
        $client = $this->adminClient();

        $client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects($target);
    }

    public function testMenuAndDashboardLeadToTheTimeline(): void
    {
        $client = $this->adminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin');

        self::assertResponseIsSuccessful();
        $links = array_filter(
            $crawler->filter('a[href]')->each(static fn ($a): array => [parse_url((string) $a->attr('href'), \PHP_URL_PATH), trim($a->text())]),
            static fn (array $link): bool => \in_array($link[0], ['/admin/audit', '/admin/audit-log'], true),
        );
        self::assertSame(['/admin/audit'], array_values(array_unique(array_column($links, 0))), 'nothing links to the old table');
        self::assertGreaterThanOrEqual(2, \count($links), 'menu entry and dashboard tile');
        self::assertStringContainsString('Audit timeline', implode(' ', array_column($links, 1)));
    }

    public function testEmptyTimeline(): void
    {
        $client = $this->adminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit?after=garbage');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-audit-empty]'));
    }

    public function testTheTimelineLoadsEntryDetailsOnlyWhenExpanded(): void
    {
        $client = $this->adminClient();
        $id = $this->entryWithStoredMarkup();

        $crawler = $client->request(Request::METHOD_GET, '/admin/audit');

        self::assertSame(\sprintf('/admin/audit/entries/%d/details', $id), $crawler->filter(\sprintf('[data-audit-entry="%d"] details', $id))->attr('data-timeline-details-url-value'));
        self::assertStringNotContainsString('Kiel', $crawler->html(), 'values are not part of the overview');
    }

    public function testEntryDetailsAreAFragmentThatRendersStoredContentAsText(): void
    {
        $client = $this->adminClient();
        $id = $this->entryWithStoredMarkup();

        $crawler = $client->request(Request::METHOD_GET, \sprintf('/admin/audit/entries/%d/details', $id));

        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('<html', $html, 'a fragment, not a page');
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('********', $html);
        self::assertCount(1, $crawler->filter('a[href="/admin/audit/requests/r1"]'));
        self::assertCount(1, $crawler->filter('a[href="/admin/audit?intent=user.admin.updated"]'));
    }

    public function testTheEntryPermalinkShowsTheDetailsOnAPage(): void
    {
        $client = $this->adminClient();
        $id = $this->entryWithStoredMarkup();

        $crawler = $client->request(Request::METHOD_GET, \sprintf('/admin/audit/entries/%d', $id));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(\sprintf('Audit entry #%d', $id), $crawler->filter('title')->text());
        self::assertCount(1, $crawler->filter(\sprintf('[data-audit-details="%d"]', $id)));
        self::assertCount(1, $crawler->filter('link[rel="stylesheet"][href*="admin-kpi"]'), 'admin-kpi.css comes only from the asset-mapper entry (#1236)');
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        // Creating the admin writes audit entries of its own; each test brings its own.
        $this->connection()->executeStatement('DELETE FROM audit_log');

        return $client;
    }

    private function insert(string $at, string $requestId, string $origin, ?string $intent = null, ?int $actorId = null, ?string $sessionRef = null): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO audit_log (occurred_at, request_id, actor_id, origin, action, entity_class, entity_id, changes, metadata, intent, request_id_kind, session_ref)
             VALUES (:at, :rid, :actor, :origin, 'update', 'App\\Example\\Thing', '1', '{}', NULL, :intent, 'generated', :session)",
            ['at' => $at, 'rid' => $requestId, 'actor' => $actorId, 'origin' => $origin, 'intent' => $intent, 'session' => $sessionRef],
        );
    }

    /** One request with PAGE_SIZE + 2 entries: the first page shows PAGE_SIZE of them. */
    private function bigRequest(): void
    {
        foreach (range(0, AuditTimelineService::PAGE_SIZE + 1) as $i) {
            $this->insert(\sprintf('2026-11-13 09:%02d:%02d', intdiv($i, 60), $i % 60), 'big', 'cli');
        }
    }

    /** An entry whose stored changes and metadata contain markup and a masked password. */
    private function entryWithStoredMarkup(): int
    {
        $this->insert('2026-11-13 09:00:00', 'r1', 'http', 'user.admin.updated');
        $id = $this->lastEntryId();
        $this->connection()->executeStatement(
            'UPDATE audit_log SET changes = :changes, metadata = :metadata WHERE id = :id',
            [
                'id' => $id,
                'changes' => json_encode(['name' => ['old' => 'Kiel', 'new' => '<script>alert(1)</script>'], 'password' => ['old' => '********', 'new' => '********']], \JSON_THROW_ON_ERROR),
                'metadata' => json_encode(['intent' => 'user.admin.updated', 'userAgent' => '<img src=x onerror=alert(2)>'], \JSON_THROW_ON_ERROR),
            ],
        );

        return $id;
    }

    private function lastEntryId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT MAX(id) FROM audit_log');
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
