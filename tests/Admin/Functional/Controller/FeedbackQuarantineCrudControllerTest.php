<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Feedback\Domain\Enum\FeedbackStatus;
use App\User\Domain\Entity\User;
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
final class FeedbackQuarantineCrudControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private const string MARKUP = '<img src="https://tracker.example.test/p.gif"><script>alert(1)</script> visit https://spam.example.test';

    public function testOnlyAdminsCanOpenTheQuarantine(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'plain-user']));

        $client->request(Request::METHOD_GET, '/admin/feedback-quarantine');

        self::assertResponseStatusCodeSame(403);
    }

    public function testQuarantineListsOnlyQuarantinedEntriesWithReasons(): void
    {
        [$client] = $this->loggedInAdmin();
        $this->feedback('Normal feedback text', quarantined: false);
        $this->feedback('Quarantined spam text', quarantined: true);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback-quarantine');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Feedback quarantine — 1 entry');
        $table = $crawler->filter('table')->text();
        self::assertSame(
            ['Quarantined spam text', 'missing_page_context'],
            array_values(array_filter(['Quarantined spam text', 'missing_page_context', 'Normal feedback text'], static fn (string $text): bool => str_contains($table, $text))),
        );
    }

    public function testTheDetailShowsTheQuarantinedContentAsPlainText(): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback(self::MARKUP, quarantined: true);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback-quarantine/'.$id);

        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertSame(
            [false, false, true, 0, 1],
            [
                str_contains($html, '<img src="https://tracker.example.test'),
                str_contains($html, '<script>alert(1)</script>'),
                str_contains($html, '&lt;img src=&quot;https://tracker.example.test/p.gif&quot;&gt;'),
                $crawler->filter('a[href*="spam.example.test"]')->count(),
                $crawler->filter('pre.ea-plain-text-pre')->count(),
            ],
        );
    }

    public function testTheListPreviewIsEscapedAndDropsLinks(): void
    {
        [$client] = $this->loggedInAdmin();
        $this->feedback(self::MARKUP, quarantined: true);

        $crawler = $client->request(Request::METHOD_GET, '/admin/feedback-quarantine');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('table img'));
        self::assertStringContainsString('&lt;img src=&quot;', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('spam.example.test', $crawler->filter('table')->text());
    }

    public function testTheReleaseConfirmationNamesTheEntryInsteadOfItsText(): void
    {
        [$client] = $this->loggedInAdmin();
        self::mockTime('2026-11-10 07:30:00');
        $id = $this->feedback('Legit question flagged by mistake', quarantined: true);

        $form = $this->releaseForm($client, $id);

        self::assertSame(
            \sprintf('Release feedback #%d from 10.11.2026 07:30? It moves to the normal feedback list; no notification is sent.', $id),
            $form->filter('[data-action-confirmation-message]')->attr('data-action-confirmation-message'),
        );
    }

    public function testReleaseMovesTheEntryBackWithoutNotification(): void
    {
        [$client, $admin] = $this->loggedInAdmin();
        $id = $this->feedback('Legit question flagged by mistake', quarantined: true);

        $client->request(Request::METHOD_POST, (string) $this->releaseForm($client, $id)->attr('action'));

        self::assertResponseRedirects();
        $feedback = $this->reload($id);
        self::assertSame(
            [false, [], $admin->getId(), FeedbackStatus::NEW, 0],
            [
                $feedback->isQuarantined(),
                $feedback->getClassificationReasons(),
                $feedback->getClassifiedBy()?->getId(),
                $feedback->getStatus(),
                (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM notification'),
            ],
        );
    }

    public function testReleaseWithoutValidTokenChangesNothing(): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback('Spam', quarantined: true);

        $client->request(Request::METHOD_POST, \sprintf('/admin/feedback-quarantine/%d/release?token=forged', $id));

        self::assertResponseRedirects();
        self::assertTrue($this->reload($id)->isQuarantined());
    }

    public function testTheTokenOfTheRenderedDialogDeletesTheEntry(): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback('Spam to delete', quarantined: true);
        $token = (string) $client->request(Request::METHOD_GET, '/admin/feedback-quarantine/'.$id)
            ->filter('#action-confirmation-form input[name="token"]')->attr('value');

        $client->request(Request::METHOD_POST, \sprintf('/admin/feedback-quarantine/%d/delete', $id), ['token' => $token]);

        self::assertResponseRedirects();
        self::assertNull($this->find($id));
    }

    public function testAForgedDeleteTokenDeletesNothing(): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback('Spam with a forged token', quarantined: true);

        $client->request(Request::METHOD_POST, \sprintf('/admin/feedback-quarantine/%d/delete', $id), ['token' => 'forged']);

        self::assertResponseRedirects();
        self::assertNotNull($this->find($id));
    }

    public function testReleaseIsNotReachableByGet(): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback('Spam', quarantined: true);

        $client->request(Request::METHOD_GET, \sprintf('/admin/feedback-quarantine/%d/release', $id));

        self::assertTrue($this->reload($id)->isQuarantined());
    }

    public function testBatchReleaseMovesTheSelectedEntriesBack(): void
    {
        [$client] = $this->loggedInAdmin();
        $one = $this->feedback('Release one', quarantined: true);
        $two = $this->feedback('Release two', quarantined: true);
        $kept = $this->feedback('Stays in quarantine', quarantined: true);

        $this->batch($client, 'batchRelease', 'batch-release', [$one, $two]);

        self::assertResponseRedirects();
        self::assertSame(
            [false, false, true],
            [$this->reload($one)->isQuarantined(), $this->reload($two)->isQuarantined(), $this->reload($kept)->isQuarantined()],
        );
    }

    public function testBatchDeleteRemovesTheSelectedQuarantinedEntriesButNeverNormalFeedback(): void
    {
        [$client] = $this->loggedInAdmin();
        $one = $this->feedback('Delete one', quarantined: true);
        $two = $this->feedback('Delete two', quarantined: true);
        $normal = $this->feedback('Normal entry', quarantined: false);

        $this->batch($client, 'batchDelete', 'batch-delete', [$one, $two, $normal]);

        self::assertResponseRedirects();
        self::assertSame([$normal], array_values(array_filter([$one, $two, $normal], fn (int $id): bool => $this->find($id) instanceof Feedback)), 'only the normal entry is left');
    }

    #[DataProvider('batchActions')]
    public function testABatchActionWithAForgedTokenChangesNothing(string $action, string $path): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback('Spam', quarantined: true);

        $this->batch($client, $action, $path, [$id], 'forged');

        self::assertResponseRedirects();
        self::assertTrue($this->reload($id)->isQuarantined());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function batchActions(): iterable
    {
        yield 'release' => ['batchRelease', 'batch-release'];
        yield 'delete' => ['batchDelete', 'batch-delete'];
    }

    public function testTheQuarantineSendsANormalEntryToTheNormalView(): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback('Normal feedback text', quarantined: false);

        $client->request(Request::METHOD_GET, '/admin/feedback-quarantine/'.$id);

        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/feedback/'.$id, (string) $client->getResponse()->headers->get('Location'));
    }

    public function testNormalViewSendsQuarantinedEntriesToTheQuarantine(): void
    {
        [$client] = $this->loggedInAdmin();
        $id = $this->feedback('Quarantined spam text', quarantined: true);

        $client->request(Request::METHOD_GET, '/admin/feedback/'.$id);

        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/feedback-quarantine/'.$id, (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTheMoveConfirmationNamesTheEntry(): void
    {
        [$client] = $this->loggedInAdmin();
        self::mockTime('2026-11-10 07:30:00');
        $id = $this->feedback('Spam that slipped through', quarantined: false);

        $form = $this->moveForm($client, $id);

        self::assertSame(
            \sprintf('Move feedback #%d from 10.11.2026 07:30 to the quarantine? It leaves the feedback list and the open count.', $id),
            $form->filter('[data-action-confirmation-message]')->attr('data-action-confirmation-message'),
        );
    }

    public function testMissedSpamIsMovedIntoTheQuarantineAsAManualDecision(): void
    {
        [$client, $admin] = $this->loggedInAdmin();
        $id = $this->feedback('Spam that slipped through', quarantined: false);

        $client->request(Request::METHOD_POST, (string) $this->moveForm($client, $id)->attr('action'));

        self::assertResponseRedirects();
        $feedback = $this->reload($id);
        self::assertSame(
            [true, ['manual'], null, $admin->getId()],
            [$feedback->isQuarantined(), $feedback->getClassificationReasons(), $feedback->getSpamScore(), $feedback->getClassifiedBy()?->getId()],
        );
        self::assertNotNull($feedback->getQuarantineReportedAt(), 'a manual quarantine is not reported in the summary');
    }

    private function moveForm(KernelBrowser $client, int $id): Crawler
    {
        $form = $client->request(Request::METHOD_GET, '/admin/feedback/'.$id)
            ->filter(\sprintf('form[action*="/admin/feedback/%d/move-to-quarantine"]', $id));
        self::assertCount(1, $form);

        return $form;
    }

    private function releaseForm(KernelBrowser $client, int $id): Crawler
    {
        $form = $client->request(Request::METHOD_GET, '/admin/feedback-quarantine/'.$id)
            ->filter(\sprintf('form[action*="/admin/feedback-quarantine/%d/release"]', $id));
        self::assertCount(1, $form, 'release is a POST form');

        return $form;
    }

    /**
     * Posts a batch action with the token the list renders for it, or with the given one.
     *
     * @param list<int> $ids
     */
    private function batch(KernelBrowser $client, string $action, string $path, array $ids, ?string $token = null): void
    {
        $token ??= (string) $client->request(Request::METHOD_GET, '/admin/feedback-quarantine')
            ->filter(\sprintf('[data-action-name="%s"]', $action))->attr('data-action-csrf-token');

        $client->request(Request::METHOD_POST, '/admin/feedback-quarantine/'.$path, [
            'batchActionName' => $action,
            'batchActionEntityIds' => array_map(strval(...), $ids),
            'batchActionCsrfToken' => $token,
            'entityFqcn' => Feedback::class,
        ]);
    }

    private function find(int $id): ?Feedback
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(Feedback::class, $id);
    }

    /** @return array{KernelBrowser, User} */
    private function loggedInAdmin(): array
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'quarantine-admin']);
        $client->loginUser($admin);

        return [$client, $admin];
    }

    private function feedback(string $message, bool $quarantined): int
    {
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage($message)
            ->setGuestEmail('guest@example.test')
            ->setPageUrl('https://example.test/');
        if ($quarantined) {
            $feedback->quarantine(['missing_page_context', 'token_only_message'], 7, null, new \DateTimeImmutable('2026-11-10 08:00:00'));
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($feedback);
        $entityManager->flush();

        return (int) $feedback->getId();
    }

    private function reload(int $id): Feedback
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $feedback = $entityManager->find(Feedback::class, $id);
        self::assertInstanceOf(Feedback::class, $feedback);

        return $feedback;
    }
}
