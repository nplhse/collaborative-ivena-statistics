<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\PostCategory;
use App\Content\Domain\Entity\PostTag;
use App\Content\Infrastructure\Factory\PostCategoryFactory;
use App\Content\Infrastructure\Factory\PostTagFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Blog tags and categories share one admin form: the name is edited, the slug follows it.
 */
#[ResetDatabase]
final class PostTaxonomyCrudControllerTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'blog-admin']));
    }

    /**
     * @return iterable<string, array{string, class-string<PostCategory|PostTag>}>
     */
    public static function taxonomies(): iterable
    {
        yield 'tag' => ['post-tag', PostTag::class];
        yield 'category' => ['post-category', PostCategory::class];
    }

    /**
     * @param class-string<PostCategory|PostTag> $class
     */
    #[DataProvider('taxonomies')]
    public function testTheIndexListsTheNamesAlphabetically(string $slug, string $class): void
    {
        $this->create($class, 'Zuweisung', 'zuweisung');
        $this->create($class, 'Auswertung', 'auswertung');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/'.$slug);

        self::assertResponseIsSuccessful();
        self::assertSame(['Auswertung', 'Zuweisung'], $crawler->filter('td[data-column="name"]')->each(static fn (Crawler $cell): string => trim($cell->text())));
    }

    /**
     * @param class-string<PostCategory|PostTag> $class
     */
    #[DataProvider('taxonomies')]
    public function testTheDetailShowsTheNameAndTheSlug(string $slug, string $class): void
    {
        $entity = $this->create($class, 'Auswertung', 'auswertung');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/'.$slug.'/'.$entity->getId());

        self::assertResponseIsSuccessful();
        $values = $crawler->filter('.field-value')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(['Auswertung', 'auswertung'], array_values(array_intersect(['Auswertung', 'auswertung'], $values)));
    }

    /**
     * @param class-string<PostCategory|PostTag> $class
     */
    #[DataProvider('taxonomies')]
    public function testCreatingDerivesTheSlugFromTheName(string $slug, string $class): void
    {
        $this->submit('/admin/'.$slug.'/new', $class, 'Notaufnahme Größe');

        self::assertResponseRedirects();
        self::assertSame('notaufnahme-grosse', $this->stored($class, 'Notaufnahme Größe')->getSlug());
    }

    /**
     * @param class-string<PostCategory|PostTag> $class
     */
    #[DataProvider('taxonomies')]
    public function testEditingTheNameUpdatesTheSlug(string $slug, string $class): void
    {
        $entity = $this->create($class, 'Alter Name', 'alter-name');

        $this->submit('/admin/'.$slug.'/'.$entity->getId().'/edit', $class, 'Neuer Name');

        self::assertResponseRedirects();
        self::assertSame('neuer-name', $this->stored($class, 'Neuer Name')->getSlug());
    }

    /**
     * @param class-string<PostCategory|PostTag> $class
     */
    private function create(string $class, string $name, string $slug): PostCategory|PostTag
    {
        $attributes = ['name' => $name, 'slug' => $slug];

        return PostTag::class === $class ? PostTagFactory::createOne($attributes) : PostCategoryFactory::createOne($attributes);
    }

    /**
     * @param class-string<PostCategory|PostTag> $class
     */
    private function submit(string $url, string $class, string $name): void
    {
        $formName = new \ReflectionClass($class)->getShortName();
        $crawler = $this->client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter(\sprintf('form[name="%s"]', $formName))->form([$formName.'[name]' => $name]));
    }

    /**
     * @param class-string<PostCategory|PostTag> $class
     */
    private function stored(string $class, string $name): PostCategory|PostTag
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $entity = $entityManager->getRepository($class)->findOneBy(['name' => $name]);
        self::assertInstanceOf($class, $entity);

        return $entity;
    }
}
