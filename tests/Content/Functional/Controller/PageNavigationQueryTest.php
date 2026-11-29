<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Tests\Support\Content\RecordedQueries;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The page tree is loaded only where a page navigation is rendered, and then once. That one request loads it once
 * for several navigations is covered by PageNavigationTreeProviderTest and PageNavigationComponentTest.
 */
#[ResetDatabase]
final class PageNavigationQueryTest extends WebTestCase
{
    use Factories;

    #[DataProvider('pages')]
    public function testTheTreeIsLoadedOnlyWhereANavigationIsShown(string $uri, int $expected): void
    {
        $client = self::createClient();
        $this->createPages();

        $count = $this->treeQueryCount($client, $uri);

        self::assertSame($expected, $count);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function pages(): iterable
    {
        yield 'page view' => ['/nav-query-parent/nav-query-child', 1];
        yield 'start page without navigation' => ['/', 0];
        yield 'blog sidebar' => ['/blog', 1];
    }

    private function createPages(): void
    {
        $parent = PageFactory::createOne(['title' => 'Parent', 'slug' => 'nav-query-parent', 'status' => PageTranslation::STATUS_PUBLISHED]);
        PageFactory::createOne([
            'title' => 'Child',
            'slug' => 'nav-query-child',
            'parent' => $parent,
            'status' => PageTranslation::STATUS_PUBLISHED,
            'content' => [['type' => 'richtext', 'data' => ['html' => '<p>Child</p>']]],
        ]);
    }

    /**
     * Counts the tree query (pages joined with their parent); the header and footer key lookup does not join the parent.
     */
    private function treeQueryCount(KernelBrowser $client, string $uri): int
    {
        $client->enableProfiler();
        $client->request(Request::METHOD_GET, $uri);
        self::assertResponseIsSuccessful();

        return RecordedQueries::count($client, '/\bFROM page \w+ LEFT JOIN page\b/i');
    }
}
