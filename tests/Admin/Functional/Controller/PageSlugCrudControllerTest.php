<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Slug and path of the page translation form. How a slug is generated from a title is tested in tests/Content.
 */
#[ResetDatabase]
final class PageSlugCrudControllerTest extends WebTestCase
{
    use Factories;

    #[DataProvider('createdSlugs')]
    public function testANewTranslationGetsItsSlugAndPath(string $title, string $slug, string $expectedSlug, string $expectedPath): void
    {
        $client = $this->createAdminClient();
        $page = $this->createPageWithoutTranslation();

        $client->submit($this->newTranslationForm($client, $page, $title, $slug));

        self::assertResponseRedirects();
        $translation = $this->reload($page)->translation('en');
        self::assertInstanceOf(PageTranslation::class, $translation);
        self::assertSame([$expectedSlug, $expectedPath], [$translation->getSlug(), $translation->getPath()]);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function createdSlugs(): iterable
    {
        yield 'empty slug: generated from the title' => ['Generated Page Title', '', 'generated-page-title', '/generated-page-title'];
        yield 'manual slug: kept as entered' => ['Different Page Title', 'custom-page-slug', 'custom-page-slug', '/custom-page-slug'];
    }

    public function testUpdateTranslationPreservesManualSlugWhenTitleChanges(): void
    {
        $client = $this->createAdminClient();
        $page = PageFactory::createOne([
            'title' => 'Original Page',
            'slug' => 'keep-page-slug',
            'status' => PageTranslation::STATUS_DRAFT,
        ]);
        $translation = $page->translation('en');
        self::assertInstanceOf(PageTranslation::class, $translation);
        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page-translation/%d/edit', $translation->getId()));
        $form = $crawler->selectButton('Save changes')->form();
        $form['PageTranslation[title]'] = 'Renamed Page';
        $form['PageTranslation[slug]'] = 'keep-page-slug';

        $client->submit($form);

        self::assertResponseRedirects();
        $updated = $this->reload($page)->translation('en');
        self::assertInstanceOf(PageTranslation::class, $updated);
        self::assertSame(
            ['keep-page-slug', '/keep-page-slug', 'Renamed Page'],
            [$updated->getSlug(), $updated->getPath(), $updated->getTitle()],
        );
    }

    public function testCreateTranslationWithInvalidSlugShowsValidationError(): void
    {
        $client = $this->createAdminClient();
        $page = $this->createPageWithoutTranslation();

        $client->submit($this->newTranslationForm($client, $page, 'Invalid Slug Page', 'Invalid Slug!'));

        self::assertResponseIsUnprocessable();
        self::assertNull($this->reload($page)->translation('en'));
    }

    private function createPageWithoutTranslation(): Page
    {
        return PageFactory::new()->withoutDefaultTranslation()->create([
            'slug' => 'structural-page',
            'path' => '/structural-page',
        ]);
    }

    private function newTranslationForm(KernelBrowser $client, Page $page, string $title, string $slug): Form
    {
        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/page-translation/new?pageId=%d&locale=en', $page->getId()));
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Create')->form();
        $form['PageTranslation[page]'] = (string) $page->getId();
        $form['PageTranslation[locale]'] = 'en';
        $form['PageTranslation[title]'] = $title;
        $form['PageTranslation[slug]'] = $slug;
        $form['PageTranslation[status]'] = PageTranslation::STATUS_DRAFT;

        return $form;
    }

    private function reload(Page $page): Page
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $reloaded = $entityManager->find(Page::class, $page->getId());
        self::assertInstanceOf(Page::class, $reloaded);

        return $reloaded;
    }

    private function createAdminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'page-slug-admin']));

        return $client;
    }
}
