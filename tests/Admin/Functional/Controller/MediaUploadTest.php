<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\MediaType;
use App\Content\Infrastructure\Media\MediaStorage;
use App\Content\Infrastructure\Repository\MediaRepository;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Upload and replacement of media files through the media library (ADR 039). Deleting is tested in
 * MediaCrudControllerTest.
 */
#[ResetDatabase]
final class MediaUploadTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private const string PNG_3X2 = 'iVBORw0KGgoAAAANSUhEUgAAAAMAAAACCAIAAAASFvFNAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgwAQAABQAAWX1h1kAAAAASUVORK5CYII=';

    /** @var list<string> */
    private array $temporaryFiles = [];

    /** @var list<string> */
    private array $temporaryDirectories = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }
        foreach ($this->temporaryDirectories as $directory) {
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function testUploadStoresTheFileInTheMonthOfTheUploadWithItsMetadata(): void
    {
        $client = $this->adminClient();
        self::mockTime('2026-11-21 10:00:00');

        $media = $this->upload($client, $this->png(), 'Team photo.png');

        self::assertMatchesRegularExpression('#^originals/2026/11/[0-9a-f-]{36}\.png$#', (string) $media->getStorageKey());
        self::assertSame(
            ['Team photo.png', 'image/png', MediaType::IMAGE, 3, 2],
            [$media->getOriginalFilename(), $media->getMimeType(), $media->getType(), $media->getWidth(), $media->getHeight()],
        );
    }

    public function testUploadStoresTheSizeAndTheChecksumOfTheStoredBytes(): void
    {
        $client = $this->adminClient();
        $bytes = (string) base64_decode(self::PNG_3X2, true);

        $media = $this->upload($client, $this->png(), 'checksum.png');

        self::assertSame(
            [\strlen($bytes), hash('sha256', $bytes), hash('sha256', $bytes)],
            [$media->getSize(), $media->getChecksumSha256(), hash_file('sha256', $this->storage()->absolutePath((string) $media->getStorageKey()))],
        );
    }

    public function testDetailPageShowsTheNewUrl(): void
    {
        $client = $this->adminClient();
        $media = $this->upload($client, $this->png(), 'preview.png');

        $client->request(Request::METHOD_GET, '/admin/media/'.$media->getId());

        self::assertResponseIsSuccessful();
        $url = '/media/'.substr((string) $media->getStorageKey(), \strlen('originals/'));
        self::assertSelectorExists(sprintf('[data-testid="media-detail-preview"][src="%s"]', $url));
        self::assertStringContainsString($url, (string) $client->getCrawler()->filter('#media-snippet')->text());
    }

    public function testReplacingTheFileStoresTheNewFileUnderANewKey(): void
    {
        $client = $this->adminClient();
        $media = $this->upload($client, $this->png(), 'first.png');
        $oldKey = (string) $media->getStorageKey();

        $this->replaceFile($client, $media, $this->pdf());

        $replaced = $this->find((int) $media->getId());
        self::assertNotSame($oldKey, $replaced->getStorageKey());
        self::assertSame([MediaType::PDF, null], [$replaced->getType(), $replaced->getWidth()]);
        self::assertFileExists($this->storage()->absolutePath((string) $replaced->getStorageKey()));
    }

    public function testReplacingTheFileRemovesTheOldFile(): void
    {
        $client = $this->adminClient();
        $media = $this->upload($client, $this->png(), 'first.png');
        $oldKey = (string) $media->getStorageKey();

        $this->replaceFile($client, $media, $this->pdf());

        self::assertFileDoesNotExist($this->storage()->absolutePath($oldKey));
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'media-admin']));

        return $client;
    }

    private function upload(KernelBrowser $client, string $path, string $name): Media
    {
        $crawler = $client->request(Request::METHOD_GET, '/admin/media/new');
        $form = $crawler->filter('form[name="Media"]')->form();
        $this->fileField($form)->upload($this->renamed($path, $name));
        $form['Media[title]'] = $name;
        $client->submit($form);

        self::assertResponseRedirects();
        $media = self::getContainer()->get(MediaRepository::class)->findOneBy(['title' => $name]);
        self::assertInstanceOf(Media::class, $media);

        return $media;
    }

    private function replaceFile(KernelBrowser $client, Media $media, string $path): void
    {
        $form = $client->request(Request::METHOD_GET, '/admin/media/'.$media->getId().'/edit')->filter('form[name="Media"]')->form();
        $this->fileField($form)->upload($path);
        $client->submit($form);

        self::assertResponseRedirects();
    }

    private function fileField(Form $form): FileFormField
    {
        $field = $form->get('Media[file]');
        self::assertInstanceOf(FileFormField::class, $field);

        return $field;
    }

    private function find(int $id): Media
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $entityManager->clear();
        $media = $entityManager->find(Media::class, $id);
        self::assertInstanceOf(Media::class, $media);

        return $media;
    }

    private function storage(): MediaStorage
    {
        return self::getContainer()->get(MediaStorage::class);
    }

    private function png(): string
    {
        return $this->temporaryFile('.png', (string) base64_decode(self::PNG_3X2, true));
    }

    private function pdf(): string
    {
        return $this->temporaryFile('.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    private function temporaryFile(string $suffix, string $bytes): string
    {
        $path = sys_get_temp_dir().'/media-upload-'.bin2hex(random_bytes(4)).$suffix;
        file_put_contents($path, $bytes);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /** Copy of a file under the given name, so the upload carries it as the original file name. */
    private function renamed(string $path, string $name): string
    {
        $directory = sys_get_temp_dir().'/media-upload-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $this->temporaryDirectories[] = $directory;
        $target = $directory.'/'.$name;
        copy($path, $target);
        $this->temporaryFiles[] = $target;

        return $target;
    }
}
