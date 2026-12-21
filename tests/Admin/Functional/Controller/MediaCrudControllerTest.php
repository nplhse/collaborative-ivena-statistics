<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\MediaType;
use App\Content\Infrastructure\Factory\MediaFactory;
use App\Content\Infrastructure\Media\MediaStorage;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The media library pages. Uploading and replacing files is tested in MediaUploadTest.
 */
#[ResetDatabase]
final class MediaCrudControllerTest extends WebTestCase
{
    public function testAPlainUserIsForbidden(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'media-user']));

        $client->request(Request::METHOD_GET, '/admin/media');

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheIndexListsTheMediaWithoutTimestampColumns(): void
    {
        $client = $this->adminClient();
        MediaFactory::createOne(['originalFilename' => 'list-test.png', 'title' => 'List test image', 'type' => MediaType::IMAGE]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/media');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Media library');
        self::assertSelectorTextContains('table', 'List test image');
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame([], array_values(array_intersect(['Created', 'Updated'], $headers)));
    }

    public function testTheDetailCopiesTheSnippetThroughTheStimulusController(): void
    {
        $client = $this->adminClient();
        $media = MediaFactory::createOne(['originalFilename' => 'detail-test.png']);

        $client->request(Request::METHOD_GET, '/admin/media/'.$media->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'detail-test.png');
        self::assertSelectorExists('[data-controller~="copy-to-clipboard"]');
        self::assertSelectorNotExists('#media-snippet-copy');
        self::assertStringNotContainsString("document.getElementById('media-snippet-copy')", (string) $client->getResponse()->getContent());
    }

    public function testTheDetailOffersACaptionForTheSnippetOfAnImagePrefilledWithTheTitle(): void
    {
        $client = $this->adminClient();
        $media = MediaFactory::createOne(['title' => 'Explorer view', 'type' => MediaType::IMAGE]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/media/'.$media->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('Explorer view', $crawler->filter('[data-controller~="media-snippet-caption"] #media-snippet-caption')->attr('value'));
    }

    public function testTheFileInputPreviewsThroughTheStimulusControllerWithoutAnInlineHandler(): void
    {
        $client = $this->adminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin/media/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="file-input-preview"]');
        $fileInput = $crawler->filter('input[type="file"]');
        self::assertSame(
            [1, null, true],
            [$fileInput->count(), $fileInput->attr('onchange'), str_contains((string) $fileInput->attr('data-action'), 'file-input-preview#preview')],
        );
    }

    public function testDeletingRemovesTheRecordAndTheStoredFile(): void
    {
        $client = $this->adminClient();
        $media = MediaFactory::createOne();
        $id = $media->getId();
        $path = self::getContainer()->get(MediaStorage::class)->absolutePath((string) $media->getStorageKey());
        self::assertFileExists($path);
        $token = (string) $client->request(Request::METHOD_GET, '/admin/media/'.$id)
            ->filter('#action-confirmation-form input[name="token"]')->attr('value');

        $client->request(Request::METHOD_POST, '/admin/media/'.$id.'/delete', ['token' => $token]);

        self::assertResponseRedirects();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertNull($entityManager->find(Media::class, $id));
        self::assertFileDoesNotExist($path);
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'media-admin']));

        return $client;
    }
}
