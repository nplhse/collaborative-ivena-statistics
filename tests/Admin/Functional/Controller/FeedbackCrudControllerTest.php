<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Feedback\Domain\Enum\FeedbackStatus;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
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
final class FeedbackCrudControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private const string PLATFORM = 'Collaborative IVENA statistics';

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

    public function testTheDetailPreparesAReplyToAUserInTheirLanguage(): void
    {
        $client = $this->loggedInAdmin();
        self::mockTime('2026-12-08 14:05:00');
        $user = UserFactory::createOne(['username' => 'anna', 'email' => 'anna@example.test', 'locale' => 'de']);
        $feedback = $this->persist($this->replyFeedback("Die Grafik ist leer.\nBitte prüfen.")->setSubmittedBy($user));

        $card = $this->replyCard($client, $feedback);

        $subject = \sprintf('Ihr Feedback zu %s vom 08.12.2026', self::PLATFORM);
        self::assertSame(['anna@example.test', $subject], [$card->filter('[data-testid="feedback-reply-recipient"]')->text(), $card->filter('[data-testid="feedback-reply-subject"]')->text()]);
        self::assertStringStartsWith(
            \sprintf('Ihr Feedback zu %s vom 08.12.2026 um 14:05 Uhr', self::PLATFORM)."\nKategorie: Fehler\nSeite: /statistics/overview\n\n> Die Grafik ist leer.\n> Bitte prüfen.\n\n".self::PLATFORM,
            $card->filter('[data-testid="feedback-reply-plain"]')->text(normalizeWhitespace: false),
        );
        $mail = $card->filter('[data-testid="feedback-reply-mail"]');
        self::assertStringStartsWith('mailto:anna@example.test?subject='.rawurlencode($subject).'&body=%0D%0A%0D%0A%0D%0AIhr%20Feedback', (string) $mail->attr('href'));
        self::assertNull($mail->attr('data-action'), 'a short text goes into the link, nothing is copied');
        self::assertCount(0, $card->filter('[data-testid="feedback-reply-long-text"]'));
    }

    public function testAGuestGetsTheReplyInTheDefaultLanguage(): void
    {
        $client = $this->loggedInAdmin('de');
        self::mockTime('2026-12-08 14:05:00');
        $feedback = $this->persist($this->replyFeedback('Question about the map')->setGuestEmail('guest@example.test'));

        $card = $this->replyCard($client, $feedback);

        self::assertSame(
            ['guest@example.test', \sprintf('Your feedback on %s from 2026-12-08', self::PLATFORM)],
            [$card->filter('[data-testid="feedback-reply-recipient"]')->text(), $card->filter('[data-testid="feedback-reply-subject"]')->text()],
        );
    }

    public function testWithoutAnAddressTheMailButtonIsHiddenAndTheCardSaysWhy(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->persist($this->replyFeedback('Anonymous guest without address'));

        $card = $this->replyCard($client, $feedback);

        self::assertCount(0, $card->filter('[data-testid="feedback-reply-mail"]'));
        self::assertStringContainsString('No email address', $card->filter('[data-testid="feedback-reply-no-recipient"]')->text());
        self::assertCount(1, $card->filter('[data-testid="feedback-reply-copy"]'), 'the text can still be copied');
    }

    public function testALongMessageOpensTheMailWithoutBodyAndCopiesTheCompleteText(): void
    {
        $client = $this->loggedInAdmin();
        // 4,000 characters: 160 lines of 24 characters with umlauts, 159 line breaks and a final "!".
        $message = implode("\n", array_fill(0, 160, 'Zeile mit Ümläuten äöüß.')).'!';
        $feedback = $this->persist($this->replyFeedback($message)->setGuestEmail('guest@example.test'));

        $card = $this->replyCard($client, $feedback);

        $mail = $card->filter('[data-testid="feedback-reply-mail"]');
        self::assertStringNotContainsString('&body=', (string) $mail->attr('href'));
        self::assertSame(['copy-to-clipboard#copy', 'true'], [$mail->attr('data-action'), $mail->attr('data-copy-to-clipboard-notice-param')]);
        self::assertCount(1, $card->filter('[data-testid="feedback-reply-long-text"]'));
        self::assertSame('Text copied, paste it into the mail.', $card->filter('[data-testid="feedback-reply-copied"]')->text());
        self::assertStringContainsString('> '.str_replace("\n", "\n> ", $message), $card->filter('[data-testid="feedback-reply-plain"]')->text(normalizeWhitespace: false));
        self::assertSame($message, $card->filter('[data-testid="feedback-reply-text"] blockquote')->text(normalizeWhitespace: false), 'the card shows the complete message');
    }

    public function testTheReplyEscapesTheMessage(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->persist($this->feedbackWithMarkup()->setGuestEmail('guest@example.test'));

        $card = $this->replyCard($client, $feedback);

        self::assertCount(0, $card->filter('img'));
        self::assertStringContainsString('<img src="https://tracker.example.test/p.gif"> broken chart', $card->filter('blockquote')->text());
    }

    public function testQuarantinedFeedbackHasNoReplyCard(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->feedback('Quarantined spam', FeedbackStatus::NEW, true);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback-quarantine/'.$feedback->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="feedback-reply"]'));
    }

    public function testMarkingAsAnsweredSetsTheStatusAndRecordsTheAdministrator(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->feedback('Answer me', FeedbackStatus::NEW, false);
        self::mockTime('2026-12-09 10:15:00');

        $client->request(Request::METHOD_POST, (string) $this->markAnsweredForm($client, (int) $feedback->getId())->attr('action'));

        self::assertResponseRedirects();
        $reloaded = $this->reload((int) $feedback->getId());
        self::assertSame(
            [FeedbackStatus::DONE, '2026-12-09 10:15:00', 'feedback-admin'],
            [$reloaded->getStatus(), $reloaded->getAnsweredAt()?->format('Y-m-d H:i:s'), $reloaded->getAnsweredBy()?->getUserIdentifier()],
        );

        $detail = $client->followRedirect();
        self::assertStringContainsString('2026-12-09 10:15', $detail->filter('body')->text());
        self::assertCount(0, $detail->filter(\sprintf('form[action*="/admin/feedback/%d/mark-answered"]', (int) $feedback->getId())), 'an answered entry offers no second answer');
        self::assertStringContainsString('2026-12-09 10:15', $client->request(Request::METHOD_GET, '/admin/feedback')->filter('table')->text(), 'the list shows the answered date');
    }

    public function testASecondMarkFromAStalePageKeepsTheFirstAnswer(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->feedback('Answered twice', FeedbackStatus::NEW, false);
        self::mockTime('2026-12-09 10:15:00');
        $action = (string) $this->markAnsweredForm($client, (int) $feedback->getId())->attr('action');
        $client->request(Request::METHOD_POST, $action);
        self::mockTime('2026-12-09 11:30:00');

        $client->request(Request::METHOD_POST, $action);

        self::assertResponseRedirects();
        self::assertSame('2026-12-09 10:15:00', $this->reload((int) $feedback->getId())->getAnsweredAt()?->format('Y-m-d H:i:s'));
        self::assertStringContainsString('The feedback was not changed', $client->followRedirect()->filter('body')->text());
    }

    public function testMarkingAsAnsweredNeedsAValidToken(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->feedback('Answer me', FeedbackStatus::NEW, false);

        $client->request(Request::METHOD_POST, \sprintf('/admin/feedback/%d/mark-answered?token=invalid', (int) $feedback->getId()));

        self::assertResponseRedirects();
        self::assertSame([FeedbackStatus::NEW, null], [$this->reload((int) $feedback->getId())->getStatus(), $this->reload((int) $feedback->getId())->getAnsweredAt()]);
    }

    public function testReopeningAnAnsweredEntryClearsTheAnswer(): void
    {
        $client = $this->loggedInAdmin();
        $feedback = $this->feedback('Answered and reopened', FeedbackStatus::NEW, false);
        $this->persist($feedback->markAnswered($this->admin(), new \DateTimeImmutable('2026-12-09 10:15:00')));
        $form = $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId().'/edit')->filter('form[name="Feedback"]')->form();
        $form['Feedback[status]'] = FeedbackStatus::NEW->value;

        $client->submit($form);

        self::assertResponseRedirects();
        $reloaded = $this->reload((int) $feedback->getId());
        self::assertSame([FeedbackStatus::NEW, null, null], [$reloaded->getStatus(), $reloaded->getAnsweredAt(), $reloaded->getAnsweredBy()]);
    }

    public function testOnlyAdminsCanOpenTheReplyOrMarkFeedbackAsAnswered(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'plain-user']));
        $feedback = $this->feedback('Not for users', FeedbackStatus::NEW, false);

        $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId());
        self::assertResponseStatusCodeSame(403);
        $client->request(Request::METHOD_POST, \sprintf('/admin/feedback/%d/mark-answered', (int) $feedback->getId()));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(FeedbackStatus::NEW, $this->reload((int) $feedback->getId())->getStatus());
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

    private function admin(): User
    {
        $admin = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['username' => 'feedback-admin']);
        self::assertInstanceOf(User::class, $admin);

        return $admin;
    }

    private function replyCard(KernelBrowser $client, Feedback $feedback): Crawler
    {
        $card = $client->request(Request::METHOD_GET, '/admin/feedback/'.$feedback->getId())->filter('[data-testid="feedback-reply"]');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $card);

        return $card;
    }

    private function markAnsweredForm(KernelBrowser $client, int $id): Crawler
    {
        $form = $client->request(Request::METHOD_GET, '/admin/feedback/'.$id)
            ->filter(\sprintf('form[action*="/admin/feedback/%d/mark-answered"]', $id));
        self::assertCount(1, $form, 'mark as answered is a POST form on the detail page');

        return $form;
    }

    private function reload(int $id): Feedback
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $feedback = $entityManager->find(Feedback::class, $id);
        self::assertInstanceOf(Feedback::class, $feedback);

        return $feedback;
    }

    private function replyFeedback(string $message): Feedback
    {
        return new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage($message)
            ->setPageUrl('https://example.test/statistics/overview?period=2026');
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
