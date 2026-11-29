<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\Post;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PostCategoryFactory;
use App\Content\Infrastructure\Factory\PostFactory;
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
 * Slug field of the blog post form. How a slug is generated from a title is tested in tests/Content.
 */
#[ResetDatabase]
final class PostSlugCrudControllerTest extends WebTestCase
{
    use Factories;

    #[DataProvider('createdSlugs')]
    public function testANewPostGetsItsSlug(string $title, string $slug, string $expected): void
    {
        $client = $this->createAdminClient();

        $client->submit($this->newPostForm($client, $title, $slug));

        self::assertResponseRedirects();
        $post = PostFactory::repository()->findOneBy(['title' => $title]);
        self::assertInstanceOf(Post::class, $post);
        self::assertSame($expected, $post->getSlug());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function createdSlugs(): iterable
    {
        yield 'empty slug: generated from the title' => ['My Generated Slug Post', '', 'my-generated-slug-post'];
        yield 'manual slug: kept as entered' => ['Different Title', 'custom-manual-slug', 'custom-manual-slug'];
    }

    public function testUpdatePostPreservesManualSlugWhenTitleChanges(): void
    {
        $client = $this->createAdminClient();
        $post = PostFactory::createOne([
            'title' => 'Original Title',
            'slug' => 'keep-this-slug',
            'status' => PostStatus::DRAFT,
        ]);
        $crawler = $client->request(Request::METHOD_GET, sprintf('/admin/post/%d/edit', $post->getId()));
        $form = $crawler->selectButton('Save changes')->form();
        $form['Post[title]'] = 'Changed Title';
        $form['Post[slug]'] = 'keep-this-slug';

        $client->submit($form);

        self::assertResponseRedirects();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $updated = PostFactory::repository()->find($post->getId());
        self::assertInstanceOf(Post::class, $updated);
        self::assertSame(['keep-this-slug', 'Changed Title'], [$updated->getSlug(), $updated->getTitle()]);
    }

    public function testCreatePostWithInvalidSlugShowsValidationError(): void
    {
        $client = $this->createAdminClient();

        $client->submit($this->newPostForm($client, 'Invalid Slug Post', 'Invalid Slug!'));

        self::assertResponseIsUnprocessable();
        self::assertNull(PostFactory::repository()->findOneBy(['title' => 'Invalid Slug Post']));
    }

    private function newPostForm(KernelBrowser $client, string $title, string $slug): Form
    {
        $category = PostCategoryFactory::createOne(['name' => 'News', 'slug' => 'news']);
        $crawler = $client->request(Request::METHOD_GET, '/admin/post/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Create')->form();
        $form['Post[title]'] = $title;
        $form['Post[slug]'] = $slug;
        $form['Post[category]'] = (string) $category->getId();
        $form['Post[status]'] = '0';
        $form['Post[content]'] = '<p>Content</p>';

        return $form;
    }

    private function createAdminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'post-slug-admin']));

        return $client;
    }
}
