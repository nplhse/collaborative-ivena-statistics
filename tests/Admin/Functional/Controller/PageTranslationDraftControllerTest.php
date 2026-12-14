<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Admin\UI\Form\PageContentDraftBuilder;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Draft autosave, discard and the explicit save of the page block editor (#967, ADR 036).
 *
 * Earlier autosaves and discards are arranged on the entity: every draft change raises the revision by one, so a
 * translation with one draft has revision 1 and one with a discarded draft revision 2. The draft content itself is
 * built in PageContentDraftBuilderTest.
 */
#[ResetDatabase]
final class PageTranslationDraftControllerTest extends WebTestCase
{
    use Factories;

    public function testAutosaveStoresIncompleteInputAsDraft(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $token = $this->openEditorToken($client, $translation);

        $client->request(Request::METHOD_POST, $this->draftUrl($translation), $this->draftPayload($token, 0, ''));

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->jsonRevision($client));
        $stored = $this->reload($translation);
        self::assertSame([['type' => 'quote', 'enabled' => true, 'data' => ['text' => '']]], $stored->getDraftContent());
        self::assertSame('Saved quote', $stored->getContent()[0]['data']['text'] ?? null);
    }

    public function testADraftLeavesThePublicPageAlone(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $this->saveDraft($translation, 'Typing');

        $client->request(Request::METHOD_GET, '/draft-test');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Saved quote');
    }

    public function testPageDetailMarksATranslationWithADraft(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $this->saveDraft($translation, 'Typing');

        $client->request(Request::METHOD_GET, $this->pageDetailUrl($translation));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Unsaved draft');
    }

    public function testPageDetailWithoutDraftHasNoMark(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();

        $client->request(Request::METHOD_GET, $this->pageDetailUrl($translation));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('body', 'Unsaved draft');
    }

    public function testEditorOpensTheDraft(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $this->saveDraft($translation, 'From draft');

        $crawler = $this->openEditor($client, $translation);

        self::assertSame('From draft', $crawler->filter('[name="PageTranslation[content][0][data][text]"]')->text());
        self::assertSame('true', $crawler->filter('[data-page-draft-has-draft-value]')->attr('data-page-draft-has-draft-value'));
    }

    public function testEditorOpensADraftWithAnEmptyMediaSelection(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $this->saveDraftFromInput($translation, [
            '0' => ['type' => 'image', 'enabled' => '1', 'position' => '0', 'data' => ['mediaId' => '', 'src' => '/a.png', 'alt' => 'A']],
            '1' => ['type' => 'cta', 'enabled' => '1', 'position' => '1', 'data' => ['mediaId' => '', 'headline' => 'Join', 'buttonLabel' => 'Go', 'buttonUrl' => '/go']],
        ]);

        $crawler = $this->openEditor($client, $translation);

        self::assertSame('/a.png', $crawler->filter('[name="PageTranslation[content][0][data][src]"]')->attr('value'));
        self::assertSame('Join', $crawler->filter('[name="PageTranslation[content][1][data][headline]"]')->attr('value'));
    }

    public function testAutosaveDoesNotWriteAuditEntries(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $token = $this->openEditorToken($client, $translation);
        $before = $this->countAuditEntries();

        $client->request(Request::METHOD_POST, $this->draftUrl($translation), $this->draftPayload($token, 0, 'Typing'));

        self::assertResponseIsSuccessful();
        self::assertSame($before, $this->countAuditEntries());
    }

    public function testAutosaveBasedOnAnOlderRevisionIsRefused(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $token = $this->openEditorToken($client, $translation);
        $this->saveDraft($translation, 'First');

        $client->request(Request::METHOD_POST, $this->draftUrl($translation), $this->draftPayload($token, 0, 'Late'));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame(1, $this->jsonRevision($client));
        self::assertSame('First', $this->reload($translation)->getDraftContent()[0]['data']['text'] ?? null);
    }

    public function testDiscardRemovesTheDraft(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $token = $this->openEditorToken($client, $translation);
        $this->saveDraft($translation, 'Draft');

        $client->request(Request::METHOD_POST, $this->draftUrl($translation).'/discard', ['_token' => $token, 'revision' => '1']);

        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->jsonRevision($client));
        self::assertFalse($this->reload($translation)->hasDraft());
    }

    public function testLateAutosaveCannotBringBackADiscardedDraft(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $token = $this->openEditorToken($client, $translation);
        $this->saveDraft($translation, 'Draft');
        $this->discardDraft($translation);

        $client->request(Request::METHOD_POST, $this->draftUrl($translation), $this->draftPayload($token, 1, 'Late'));

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $stored = $this->reload($translation);
        self::assertFalse($stored->hasDraft());
        self::assertSame(2, $stored->getDraftRevision());
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();

        $client->request(Request::METHOD_POST, $this->draftUrl($translation), $this->draftPayload('invalid', 0, 'Text'));

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertFalse($this->reload($translation)->hasDraft());
    }

    public function testNonAdminCannotSaveDrafts(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'draft-user']));
        $translation = $this->createPublishedTranslation();

        $client->request(Request::METHOD_POST, $this->draftUrl($translation), $this->draftPayload('any', 0, 'Text'));

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testExplicitSaveAppliesTheDraft(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $this->saveDraft($translation, 'From draft');
        $form = $this->openEditor($client, $translation)->selectButton('Save changes')->form();
        $values = $form->getPhpValues();
        $values['pageDraftRevision'] = '1';

        $client->request($form->getMethod(), $form->getUri(), $values);

        self::assertResponseRedirects();
        $stored = $this->reload($translation);
        self::assertSame('From draft', $stored->getContent()[0]['data']['text'] ?? null);
        self::assertFalse($stored->hasDraft());
        self::assertSame(2, $stored->getDraftRevision());
    }

    public function testExplicitSaveBasedOnAnOlderRevisionIsRefused(): void
    {
        $client = $this->createAdminClient();
        $translation = $this->createPublishedTranslation();
        $form = $this->openEditor($client, $translation)->selectButton('Save changes')->form();
        $form['PageTranslation[content][0][data][text]'] = 'This tab';
        $values = $form->getPhpValues();
        $values['pageDraftRevision'] = '0';
        // Another tab autosaves after this form was loaded.
        $this->saveDraft($translation, 'Other tab');

        $crawler = $client->request($form->getMethod(), $form->getUri(), $values);

        self::assertResponseIsUnprocessable();
        self::assertStringContainsString('changed, saved or discarded elsewhere', $crawler->filter('body')->text());
        $stored = $this->reload($translation);
        self::assertSame('Saved quote', $stored->getContent()[0]['data']['text'] ?? null);
        self::assertSame('Other tab', $stored->getDraftContent()[0]['data']['text'] ?? null);
    }

    private function createPublishedTranslation(): PageTranslation
    {
        $page = PageFactory::createOne([
            'title' => 'Draft Test',
            'slug' => 'draft-test',
            'status' => PageTranslation::STATUS_PUBLISHED,
            'visibility' => Page::VISIBILITY_PUBLIC,
            'content' => [['type' => 'quote', 'enabled' => true, 'data' => ['text' => 'Saved quote']]],
        ]);

        $translation = $page->translation('en');
        self::assertInstanceOf(PageTranslation::class, $translation);

        return $translation;
    }

    /**
     * An earlier autosave of one quote block.
     */
    private function saveDraft(PageTranslation $translation, string $text): void
    {
        $this->saveDraftFromInput($translation, $this->quoteInput($text));
    }

    /**
     * An earlier autosave of the given editor input, built like the draft controller builds it.
     *
     * @param array<array-key, mixed> $content
     */
    private function saveDraftFromInput(PageTranslation $translation, array $content): void
    {
        $stored = $this->reload($translation);
        $stored->saveDraft(self::getContainer()->get(PageContentDraftBuilder::class)->build($content));
        $this->entityManager()->flush();
    }

    private function discardDraft(PageTranslation $translation): void
    {
        $this->reload($translation)->discardDraft();
        $this->entityManager()->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function draftPayload(string $token, int $revision, string $text): array
    {
        return [
            '_token' => $token,
            'revision' => (string) $revision,
            'PageTranslation' => ['content' => $this->quoteInput($text)],
        ];
    }

    /**
     * Editor input of one quote block.
     *
     * @return array<array-key, array<string, mixed>>
     */
    private function quoteInput(string $text): array
    {
        return ['0' => ['type' => 'quote', 'enabled' => '1', 'position' => '0', 'data' => ['text' => $text]]];
    }

    private function draftUrl(PageTranslation $translation): string
    {
        return sprintf('/admin/page-translation/%d/draft', $translation->getId());
    }

    private function pageDetailUrl(PageTranslation $translation): string
    {
        $page = $translation->getPage();
        self::assertInstanceOf(Page::class, $page);

        return sprintf('/admin/page/%d', $page->getId());
    }

    private function jsonRevision(KernelBrowser $client): mixed
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['revision'] ?? null;
    }

    private function openEditor(KernelBrowser $client, PageTranslation $translation): Crawler
    {
        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page-translation/%d/edit', $translation->getId()));
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function openEditorToken(KernelBrowser $client, PageTranslation $translation): string
    {
        $token = $this->openEditor($client, $translation)
            ->filter('[data-page-draft-token-value]')
            ->attr('data-page-draft-token-value');
        self::assertNotEmpty($token);

        return (string) $token;
    }

    private function reload(PageTranslation $translation): PageTranslation
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();

        $reloaded = $entityManager->find(PageTranslation::class, $translation->getId());
        self::assertInstanceOf(PageTranslation::class, $reloaded);

        return $reloaded;
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    private function countAuditEntries(): int
    {
        return $this->entityManager()->getRepository(AuditEntry::class)->count(['entityClass' => PageTranslation::class]);
    }

    private function createAdminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'draft-admin']));

        return $client;
    }
}
