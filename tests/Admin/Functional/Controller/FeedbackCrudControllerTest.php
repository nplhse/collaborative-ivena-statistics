<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Feedback\Domain\Enum\FeedbackStatus;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class FeedbackCrudControllerTest extends WebTestCase
{
    use Factories;

    public function testTheListAndItsOpenCountLeaveQuarantinedFeedbackOut(): void
    {
        $client = $this->loggedInAdmin();
        $this->feedback('Open normal feedback', FeedbackStatus::NEW, false);
        $this->feedback('Done normal feedback', FeedbackStatus::DONE, false);
        $this->feedback('Open quarantined spam', FeedbackStatus::NEW, true);
        $this->feedback('Done quarantined spam', FeedbackStatus::DONE, true);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Feedback — 1 open');
        $table = $crawler->filter('table')->text();
        self::assertSame(
            ['Open normal feedback', 'Done normal feedback'],
            array_values(array_filter(
                ['Open normal feedback', 'Done normal feedback', 'Open quarantined spam', 'Done quarantined spam'],
                static fn (string $message): bool => str_contains($table, $message),
            )),
        );
    }

    public function testTheMenuGroupBadgeCountsOpenNormalFeedbackAndHidesOnceTheGroupIsOpen(): void
    {
        $client = $this->loggedInAdmin();
        $this->feedback('Open normal feedback', FeedbackStatus::NEW, false);
        $this->feedback('Done normal feedback', FeedbackStatus::DONE, false);
        $this->feedback('Open quarantined spam', FeedbackStatus::NEW, true);

        $groupLink = $this->feedbackMenuGroup($client->request(Request::METHOD_GET, '/admin'))->children('.ea-sidebar-item-link');

        self::assertSame(['1'], $groupLink->filter('.ea-sidebar-badge')->each(static fn (Crawler $badge): string => trim($badge->text())));
        self::assertStringContainsString('ea-sidebar-link-summary-badge', (string) $groupLink->attr('class'), 'CSS hides the group badge once the group is open');
    }

    public function testTheMenuEntriesCountTheOpenInboxAndTheWholeQuarantineInDifferentColours(): void
    {
        $client = $this->loggedInAdmin();
        $this->feedback('Open normal feedback', FeedbackStatus::NEW, false);
        $this->feedback('Done normal feedback', FeedbackStatus::DONE, false);
        $this->feedback('Open quarantined spam', FeedbackStatus::NEW, true);
        $this->feedback('Done quarantined spam', FeedbackStatus::DONE, true);

        $crawler = $client->request(Request::METHOD_GET, '/admin');

        self::assertSame(
            [['Feedback Inbox', '1', 'badge-info'], ['Quarantine', '2', 'badge-warning']],
            $this->menuEntries($crawler),
        );
        self::assertStringNotContainsString('quarantined spam', $crawler->filter('body')->text(), 'the dashboard shows no content');
    }

    public function testWithoutOpenNormalFeedbackOnlyTheQuarantineCountStays(): void
    {
        $client = $this->loggedInAdmin();
        $this->feedback('Done normal feedback', FeedbackStatus::DONE, false);
        $this->feedback('Open quarantined spam', FeedbackStatus::NEW, true);

        $crawler = $client->request(Request::METHOD_GET, '/admin');

        self::assertSame(
            [0, [['Feedback Inbox', null, null], ['Quarantine', '1', 'badge-warning']]],
            [$this->feedbackMenuGroup($crawler)->children('.ea-sidebar-item-link')->filter('.ea-sidebar-badge')->count(), $this->menuEntries($crawler)],
        );
    }

    public function testWithoutQuarantinedFeedbackTheQuarantineHasNoCount(): void
    {
        $client = $this->loggedInAdmin();
        $this->feedback('Open normal feedback', FeedbackStatus::NEW, false);

        $crawler = $client->request(Request::METHOD_GET, '/admin');

        self::assertSame([['Feedback Inbox', '1', 'badge-info'], ['Quarantine', null, null]], $this->menuEntries($crawler));
    }

    #[DataProvider('feedbackSections')]
    public function testFeedbackMenuHighlightsTheCurrentSection(string $path, string $activeLabel): void
    {
        $client = $this->loggedInAdmin();

        $crawler = $client->request(Request::METHOD_GET, $path);
        self::assertResponseIsSuccessful();

        $group = $this->feedbackMenuGroup($crawler);
        self::assertStringContainsString('is-expanded', (string) $group->attr('class'), 'the feedback group is expanded');

        $active = $group->filter('.ea-sidebar-submenu-items > li.ea-sidebar-item.is-active');
        self::assertCount(1, $active);
        self::assertSame($activeLabel, trim($active->filter('.ea-sidebar-item-label')->text()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function feedbackSections(): iterable
    {
        yield 'inbox' => ['/admin/feedback', 'Feedback Inbox'];
        yield 'quarantine' => ['/admin/feedback-quarantine', 'Quarantine'];
    }

    public function testTheListEscapesTheMessageAndTheRoute(): void
    {
        $client = $this->loggedInAdmin();
        $this->persist($this->feedbackWithMarkup());

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback');

        self::assertResponseIsSuccessful();
        self::assertSame([0, 0], [$crawler->filter('table img')->count(), $crawler->filter('table i:not([class])')->count()]);
        self::assertStringContainsString('&lt;img src=&quot;https://tracker.example.test/p.gif&quot;&gt; broken chart', (string) $client->getResponse()->getContent());
    }

    public function testTheDetailEscapesThePath(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->persist($this->feedbackWithMarkup());

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.content-body b, main b'));
    }

    public function testDetailShowsTheContextAsEscapedJson(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage('Chart is empty')
            ->setPageUrl('https://example.test/statistics')
            ->setContext([
                'route_params' => ['id' => 7],
                'extra' => ['note' => '<img src="https://tracker.example.test/c.gif">'],
            ]);
        $this->persist($feedback);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId());

        self::assertResponseIsSuccessful();
        $pre = $crawler->filter('pre.ea-json-pre');
        self::assertCount(1, $pre);
        self::assertStringContainsString('"route_params"', $pre->text());
        self::assertStringContainsString('"id": 7', $pre->text());
        self::assertCount(0, $pre->filter('img'), 'the context is escaped');
        self::assertStringContainsString('&lt;img src=\&quot;https://tracker.example.test/c.gif\&quot;&gt;', (string) $client->getResponse()->getContent());
    }

    public function testDetailShowsADashWithoutContext(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage('No context here')
            ->setPageUrl('https://example.test/');
        $this->persist($feedback);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('pre.ea-json-pre'));
    }

    public function testTheEditFormOffersTheStatusesInGermanForAGermanAdmin(): void
    {
        $client = $this->loggedInAdmin('de');
        $feedback = $this->feedback('Status form feedback', FeedbackStatus::NEW, false);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId().'/edit');

        self::assertResponseIsSuccessful();
        $options = $crawler->filter('select[name="Feedback[status]"] option')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Offen', 'Erledigt'], array_values(array_filter($options)));
    }

    public function testTheEditFormStoresTheSelectedStatus(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->feedback('Status form feedback', FeedbackStatus::NEW, false);
        $form = $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId().'/edit')->filter('form[name="Feedback"]')->form();
        $form['Feedback[status]'] = FeedbackStatus::DONE->value;

        $client->submit($form);

        self::assertResponseRedirects();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame(FeedbackStatus::DONE, $entityManager->find(Feedback::class, $feedback->getId())?->getStatus());
    }

    private function loggedInAdmin(string $locale = 'en'): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'feedback-admin', 'locale' => $locale]));

        return $client;
    }

    /**
     * Label, count and colour of the inbox and the quarantine entry in the feedback group.
     *
     * @return list<array{string, ?string, ?string}>
     */
    private function menuEntries(Crawler $crawler): array
    {
        return $this->feedbackMenuGroup($crawler)->filter('.ea-sidebar-submenu-items > li.ea-sidebar-item')->each(static function (Crawler $item): array {
            $badge = $item->filter('.ea-sidebar-badge');
            $classes = 0 === $badge->count() ? [] : explode(' ', (string) $badge->attr('class'));

            return [
                trim($item->filter('.ea-sidebar-item-label')->text()),
                0 === $badge->count() ? null : trim($badge->text()),
                array_values(array_intersect(['badge-info', 'badge-warning'], $classes))[0] ?? null,
            ];
        });
    }

    private function feedbackWithMarkup(): Feedback
    {
        return new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage('<img src="https://tracker.example.test/p.gif"> broken chart')
            ->setPageUrl('https://example.test/<b>bold</b>')
            ->setRouteName('<i>route</i>');
    }

    private function persist(Feedback $feedback): Feedback
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($feedback);
        $entityManager->flush();

        return $feedback;
    }

    private function feedbackMenuGroup(Crawler $crawler): Crawler
    {
        $group = $crawler->filter('li.ea-sidebar-item.has-submenu')->reduce(
            static fn (Crawler $item): bool => 'Feedback' === trim($item->filter('.ea-sidebar-item-link > .ea-sidebar-item-label')->text('')),
        );
        self::assertCount(1, $group, 'the sidebar has one feedback group');

        return $group;
    }

    private function feedback(string $message, FeedbackStatus $status, bool $quarantined): Feedback
    {
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage($message)
            ->setPageUrl('https://example.test/')
            ->setStatus($status);
        if ($quarantined) {
            $feedback->quarantine(['missing_page_context', 'contains_url'], 8, null, new \DateTimeImmutable('2026-11-10 08:00:00'));
        }

        return $this->persist($feedback);
    }
}
