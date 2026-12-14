<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Content\Application\Media\MediaImageFigureHtmlBuilder;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Entity\Post;
use App\Content\Domain\Entity\PostCategory;
use App\Content\Domain\Entity\PostTag;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PageFactory;
use App\Content\Infrastructure\Factory\PostCategoryFactory;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Content\Infrastructure\Factory\PostTagFactory;
use App\Tests\Support\Content\RecordedQueries;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The blog pages. Which posts a list contains, in which order and how comments are counted is covered by the
 * repository tests (PostRepository*Test, PostCommentRepositoryTest); previews and post content by
 * PostContentSanitizerTest. All posts here are published in the past, so they are due whatever the date.
 */
#[ResetDatabase]
final class BlogControllerTest extends WebTestCase
{
    use Factories;

    public function testTheIndexListsPostsWithAuthorPreviewAndSidebar(): void
    {
        $client = self::createClient();
        PostFactory::createOne([
            'title' => 'Visible Post',
            'slug' => 'visible-post',
            'content' => '<p>Hello preview</p><p>Second paragraph</p>',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-01-01 09:00:00'),
            'createdBy' => UserFactory::createOne(['username' => 'blog-author']),
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/blog');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-title', 'All posts');
        self::assertStringContainsString('blog-author', $this->postCard($crawler, 'Visible Post')->text());
        self::assertStringContainsString('Hello preview', $this->postCard($crawler, 'Visible Post')->text());
        self::assertSame(['Our Blog', 'Latest posts', 'Categories', 'Tags'], $this->sidebarHeadings($crawler));
        self::assertSelectorTextContains('.page-body .col-lg-4', 'RSS feed');
    }

    public function testAPinnedPostIsMarked(): void
    {
        $client = self::createClient();
        PostFactory::createOne(['title' => 'Pinned announcement', 'status' => PostStatus::PUBLISHED, 'publishedAt' => new \DateTimeImmutable('2026-01-01 09:00:00'), 'pinned' => true]);
        PostFactory::createOne(['title' => 'Recent news', 'status' => PostStatus::PUBLISHED, 'publishedAt' => new \DateTimeImmutable('2026-06-01 09:00:00')]);

        $crawler = $client->request(Request::METHOD_GET, '/blog');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="blog-post-pinned"]'));
        self::assertStringStartsWith('Pinned Pinned announcement', trim($crawler->filter('[data-testid="blog-post-pinned"]')->text()));
    }

    /**
     * Twelve posts; the newest is "Paginated Post 1".
     */
    #[DataProvider('listPages')]
    public function testTheIndexIsPaginated(string $uri, string $info, string $firstTitle): void
    {
        $client = self::createClient();
        $this->createPosts(12, 'Paginated Post');

        $crawler = $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.text-body-secondary', $info);
        self::assertSame($firstTitle, trim($crawler->filter('.page-body .col-lg-8 h2')->first()->text()));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function listPages(): iterable
    {
        yield 'first page, ten posts by default' => ['/blog', '1-10 of 12 posts', 'Paginated Post 1'];
        yield 'second page with a limit' => ['/blog?limit=5&page=2', '6-10 of 12 posts', 'Paginated Post 6'];
    }

    #[DataProvider('filterPages')]
    public function testAFilterPageShowsItsTitleAndPosts(string $uri, string $title): void
    {
        $client = self::createClient();
        PostFactory::createOne([
            'title' => 'News PHP',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-01-01 09:00:00'),
            'category' => PostCategoryFactory::createOne(['name' => 'News', 'slug' => 'news']),
            'tags' => [PostTagFactory::createOne(['name' => 'PHP', 'slug' => 'php'])],
        ]);

        $crawler = $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-title', $title);
        self::assertCount(1, $crawler->filter('.col-lg-8 .card')->reduce(static fn (Crawler $node): bool => str_contains($node->text(), 'News PHP')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function filterPages(): iterable
    {
        yield 'category' => ['/blog/category/news', 'Category: News'];
        yield 'tag' => ['/blog/tag/php', 'Tag: PHP'];
    }

    /**
     * The links keep the path and the limit and do not turn the slug into a query parameter.
     */
    #[DataProvider('paginatedFilterPages')]
    public function testThePaginationOfAFilterPageStaysOnThatPage(string $uri, string $linkPattern): void
    {
        $client = self::createClient();
        $this->createPosts(12, 'Tagged Post', category: PostCategoryFactory::createOne(['slug' => 'news']), tags: [PostTagFactory::createOne(['slug' => 'php'])]);

        $crawler = $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        $links = $crawler->filter('.pagination a.page-link')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
        self::assertNotSame([], $links);
        self::assertSame([], preg_grep($linkPattern, $links, \PREG_GREP_INVERT), 'links leaving the page');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function paginatedFilterPages(): iterable
    {
        yield 'category' => ['/blog/category/news?limit=5&page=2', '#^/blog/category/news\?(?=.*\blimit=5\b)(?!.*\bslug=)#'];
        yield 'tag' => ['/blog/tag/php?limit=5&page=2', '#^/blog/tag/php\?(?=.*\blimit=5\b)(?!.*\bslug=)#'];
    }

    public function testTheRssFeedListsThePosts(): void
    {
        $client = self::createClient();
        PostFactory::createOne(['title' => 'RSS visible', 'status' => PostStatus::PUBLISHED, 'publishedAt' => new \DateTimeImmutable('2026-01-01 09:00:00')]);

        $client->request(Request::METHOD_GET, '/blog/rss.xml');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/rss+xml; charset=UTF-8');
        self::assertStringContainsString('<title><![CDATA[RSS visible]]></title>', (string) $client->getResponse()->getContent());
    }

    #[DataProvider('missingPages')]
    public function testAMissingPageIsNotFound(string $uri): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, $uri);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingPages(): iterable
    {
        yield 'unknown category' => ['/blog/category/does-not-exist'];
        yield 'unknown tag' => ['/blog/tag/does-not-exist'];
        yield 'unknown post' => ['/blog/does-not-exist'];
        yield 'page zero' => ['/blog?page=0'];
    }

    public function testThePostPageRendersItsContent(): void
    {
        $client = self::createClient();
        $figure = new MediaImageFigureHtmlBuilder()->build('/uploads/media/sample.png', 'Sample', 'md', 'left');
        PostFactory::createOne([
            'slug' => 'post-with-floated-image',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-01-01 09:00:00'),
            'content' => '<p>Intro</p>'.$figure.'<p>More text</p>',
        ]);

        $client->request(Request::METHOD_GET, '/blog/post-with-floated-image');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.content.page-content-blocks figure.page-content-image--size-md.page-content-image--float-left img[src="/uploads/media/sample.png"]');
    }

    public function testThePostPageLinksToTheOlderAndNewerPost(): void
    {
        $client = self::createClient();
        PostFactory::createOne(['title' => 'Older Post', 'status' => PostStatus::PUBLISHED, 'publishedAt' => new \DateTimeImmutable('2026-01-01 07:00:00')]);
        PostFactory::createOne([
            'title' => 'Current Post',
            'slug' => 'current-post',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-01-01 08:00:00'),
            'createdBy' => UserFactory::createOne(['username' => 'detail-author']),
        ]);
        PostFactory::createOne(['title' => 'Newer Post', 'status' => PostStatus::PUBLISHED, 'publishedAt' => new \DateTimeImmutable('2026-01-01 09:00:00')]);

        $client->request(Request::METHOD_GET, '/blog/current-post');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.list-inline', 'Author: detail-author');
        self::assertSelectorTextContains('.page-prev', 'Older Post');
        self::assertSelectorTextContains('.page-next', 'Newer Post');
    }

    #[DataProvider('indexAndPost')]
    public function testTheSidebarShowsThePageNavigation(string $uri): void
    {
        $client = self::createClient();
        PageFactory::createOne(['title' => 'About us', 'slug' => 'about-us', 'status' => PageTranslation::STATUS_PUBLISHED, 'visibility' => Page::VISIBILITY_PUBLIC]);
        PageFactory::createOne(['title' => 'Members', 'slug' => 'members', 'status' => PageTranslation::STATUS_PUBLISHED, 'visibility' => Page::VISIBILITY_AUTHENTICATED]);
        $this->createPost('Named author');

        $crawler = $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertSame(['About us'], $crawler->filter('[data-testid="page-navigation"] nav a')->each(static fn (Crawler $link): string => trim($link->text())));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function indexAndPost(): iterable
    {
        yield 'index' => ['/blog'];
        yield 'post' => ['/blog/named-author'];
    }

    public function testAGuestIsSentToTheLoginToComment(): void
    {
        $client = self::createClient();
        $this->createPost('Comment target');

        $client->request(Request::METHOD_POST, '/blog/comment-target/comments', ['content' => 'Test', '_token' => 'invalid']);

        self::assertResponseRedirects('/login', Response::HTTP_FOUND);
    }

    public function testASignedInUserCanComment(): void
    {
        $client = self::createClient();
        $this->createPost('Comment target');
        $client->loginUser(UserFactory::createOne(['username' => 'blog-comment-user']));
        $token = $this->commentToken($client, '/blog/comment-target');

        $client->request(Request::METHOD_POST, '/blog/comment-target/comments', ['content' => 'Mein Kommentar', '_token' => $token]);

        self::assertResponseRedirects('/blog/comment-target', Response::HTTP_SEE_OTHER);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Mein Kommentar');
        self::assertSelectorTextContains('body', 'blog-comment-user');
    }

    public function testAnEmptyCommentLeadsBackToThePostWithoutStoringIt(): void
    {
        $client = self::createClient();
        $this->createPost('Reply target');
        $client->loginUser(UserFactory::createOne());
        $token = $this->commentToken($client, '/blog/reply-target');

        $client->request(Request::METHOD_POST, '/blog/reply-target/comments', ['content' => '', '_token' => $token]);

        self::assertResponseRedirects('/blog/reply-target');
        self::assertSame(0, PostCommentFactory::count());
    }

    public function testACommentWithAnInvalidTokenIsForbidden(): void
    {
        $client = self::createClient();
        $this->createPost('Reply target');
        $client->loginUser(UserFactory::createOne());

        $client->request(Request::METHOD_POST, '/blog/reply-target/comments', ['content' => 'Invalid csrf', '_token' => 'bad-token']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAReplyIsShownAndCounted(): void
    {
        $client = self::createClient();
        $post = $this->createPost('Reply target');
        $parent = PostCommentFactory::createOne(['post' => $post, 'content' => 'Parent comment']);
        $client->loginUser(UserFactory::createOne());
        $token = $this->commentToken($client, '/blog/reply-target');

        $client->request(Request::METHOD_POST, '/blog/reply-target/comments', ['content' => 'Nested reply', 'parent_id' => $parent->getId(), '_token' => $token]);

        self::assertResponseRedirects('/blog/reply-target', Response::HTTP_SEE_OTHER);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Nested reply');
        self::assertSelectorTextSame('section.card .card-header .badge', '2 comments', 'replies count as comments (#1456)');
    }

    #[DataProvider('viewersWithoutEditShortcut')]
    public function testOnlyAdminsSeeTheEditShortcut(?string $role): void
    {
        $client = self::createClient();
        $this->createPost('Editable Post');
        if (null !== $role) {
            $client->loginUser(UserFactory::createOne(['roles' => [$role]]));
        }

        $client->request(Request::METHOD_GET, '/blog/editable-post');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="post-edit-action"]');
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function viewersWithoutEditShortcut(): iterable
    {
        yield 'guest' => [null];
        yield 'user' => ['ROLE_USER'];
    }

    public function testAnAdminSeesTheEditShortcutToThePostBackend(): void
    {
        $client = self::createClient();
        $post = $this->createPost('Editable Post');
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/blog/editable-post');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(sprintf('[data-testid="post-edit-action"][href="/admin/post/%d/edit"]', $post->getId()));
    }

    /**
     * The tags of a post are listed alphabetically on its page and in every list ({@see PostRepositoryFindPublishedBySlugTest}).
     */
    #[DataProvider('pagesWithTags')]
    public function testThePostTagsLinkToTheirTagPages(string $uri, string $badges): void
    {
        $client = self::createClient();
        $this->createPost('Multi Tag Post', tags: [
            PostTagFactory::createOne(['name' => 'Zebra', 'slug' => 'zebra']),
            PostTagFactory::createOne(['name' => 'Alpha', 'slug' => 'alpha']),
            PostTagFactory::createOne(['name' => 'Middle', 'slug' => 'middle']),
        ]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $crawler = $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['/blog/tag/alpha', '/blog/tag/middle', '/blog/tag/zebra'],
            $crawler->filter($badges)->each(static fn (Crawler $node): string => (string) $node->attr('href')),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pagesWithTags(): iterable
    {
        yield 'post' => ['/blog/multi-tag-post', '.list-inline-item a.badge.bg-azure-lt'];
        yield 'index' => ['/blog', '.col-lg-8 .card a.badge.bg-azure-lt'];
        yield 'tag page' => ['/blog/tag/middle', '.col-lg-8 .card a.badge.bg-azure-lt'];
    }

    /**
     * One grouped count for all listed posts instead of one query per post (#1655).
     */
    #[DataProvider('lists')]
    public function testAListCountsTheCommentsOfAllPostsInOneQuery(string $uri): void
    {
        $client = self::createClient();
        $category = PostCategoryFactory::createOne(['slug' => 'news']);
        $tag = PostTagFactory::createOne(['slug' => 'php']);
        $withComment = $this->createPost('Post with a comment', category: $category, tags: [$tag]);
        PostCommentFactory::createOne(['post' => $withComment]);
        $this->createPost('Post without comments', category: $category, tags: [$tag]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $client->enableProfiler();

        $crawler = $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1 comment', $this->postCard($crawler, 'Post with a comment')->text());
        self::assertSame(1, RecordedQueries::count($client, '/\bFROM post_comment\b/i'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lists(): iterable
    {
        yield 'index' => ['/blog'];
        yield 'category' => ['/blog/category/news'];
        yield 'tag' => ['/blog/tag/php'];
    }

    #[DataProvider('indexAndPost')]
    public function testGuestsSeeOnlyTheUsernameOfTheAuthor(string $uri): void
    {
        $client = self::createClient();
        $this->createPost('Named author', author: UserFactory::createOne(['username' => 'post-author', 'displayName' => 'Paula Post']));

        $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.user-link', 'post-author');
        self::assertStringNotContainsString('Paula Post', (string) $client->getResponse()->getContent());
        self::assertSelectorExists('.user-link .avatar-inline[data-avatar="fallback"]');
    }

    #[DataProvider('indexAndPost')]
    public function testSignedInViewersSeeTheNameAndAvatarOfTheAuthor(string $uri): void
    {
        $client = self::createClient();
        $this->createPost('Named author', author: UserFactory::createOne(['username' => 'post-author', 'displayName' => 'Paula Post']));
        $client->loginUser(UserFactory::createOne(['username' => 'post-reader']));

        $client->request(Request::METHOD_GET, $uri);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.user-link', 'Paula Post');
        self::assertSelectorTextSame('.user-link .avatar-inline[data-avatar="initials"]', 'PP');
    }

    public function testGuestsSeeOnlyTheUsernameOfACommentAuthor(): void
    {
        $client = self::createClient();
        $this->createCommentBy(UserFactory::createOne(['username' => 'comment-author', 'displayName' => 'Michael Müller']));

        $client->request(Request::METHOD_GET, '/blog/named-comments');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('comment-author', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Michael Müller', (string) $client->getResponse()->getContent());
        self::assertSelectorExists('.avatar[data-avatar="fallback"]');
    }

    public function testSignedInViewersSeeTheNameOfACommentAuthor(): void
    {
        $client = self::createClient();
        $this->createCommentBy(UserFactory::createOne(['username' => 'comment-author', 'displayName' => 'Michael Müller']));
        $client->loginUser(UserFactory::createOne(['username' => 'comment-reader']));

        $client->request(Request::METHOD_GET, '/blog/named-comments');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Michael Müller');
        self::assertSelectorTextSame('.avatar[data-avatar="initials"]', 'MM');
    }

    /**
     * #2104: a post whose author was deleted stays and shows "Deleted user" in the list and on its page.
     */
    public function testAPostOfADeletedUserShowsDeletedUserAsAuthor(): void
    {
        $client = self::createClient();
        $post = $this->createPost('Orphaned post');
        // What the foreign keys do when the account is deleted.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE post SET created_by_id = NULL, updated_by_id = NULL WHERE id = :id', ['id' => $post->getId()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $crawler = $client->request(Request::METHOD_GET, '/blog');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Deleted user', $this->postCard($crawler, 'Orphaned post')->text());

        $client->request(Request::METHOD_GET, '/blog/orphaned-post');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1 + .list-inline', 'Author: Deleted user');
    }

    /**
     * #1676: a comment whose author was deleted stays and names no one.
     */
    public function testACommentOfADeletedUserIsShownWithoutAuthor(): void
    {
        $client = self::createClient();
        $comment = PostCommentFactory::createOne(['post' => $this->createPost('Orphaned comments'), 'content' => 'Written before the account was deleted']);
        // What the foreign keys do when the account is deleted.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE post_comment SET author_id = NULL, created_by_id = NULL WHERE id = :id', ['id' => $comment->getId()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $client->request(Request::METHOD_GET, '/blog/orphaned-comments');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Written before the account was deleted');
        self::assertSelectorTextSame('[data-testid="comment-author-deleted"]', 'Deleted user');
    }

    public function testCommentsOfBoardMembersAreMarked(): void
    {
        $client = self::createClient();
        $post = $this->createPost('Board comments');
        PostCommentFactory::createOne(['post' => $post, 'author' => UserFactory::new()->asBoardMember()->create(), 'content' => 'From the board']);
        PostCommentFactory::createOne(['post' => $post, 'author' => UserFactory::new()->asParticipant()->create(), 'content' => 'From a participant']);

        $client->request(Request::METHOD_GET, '/blog/board-comments');

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-testid="comment-author-board-member"]');
    }

    /**
     * A published post whose slug follows from its title ("Comment target" → /blog/comment-target).
     *
     * @param list<PostTag> $tags
     */
    private function createPost(string $title, ?User $author = null, ?PostCategory $category = null, array $tags = []): Post
    {
        return PostFactory::createOne(array_filter([
            'title' => $title,
            'slug' => strtolower(str_replace(' ', '-', $title)),
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-01-01 09:00:00'),
            'createdBy' => $author,
            'category' => $category,
            'tags' => $tags,
        ], static fn (mixed $value): bool => null !== $value));
    }

    /**
     * Posts "<prefix> 1" (newest) to "<prefix> <count>", one minute apart.
     *
     * @param list<PostTag> $tags
     */
    private function createPosts(int $count, string $prefix, ?PostCategory $category = null, array $tags = []): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            PostFactory::createOne(array_filter([
                'title' => sprintf('%s %d', $prefix, $i),
                'status' => PostStatus::PUBLISHED,
                'publishedAt' => new \DateTimeImmutable(sprintf('2026-01-01 09:%02d:00', 59 - $i)),
                'category' => $category,
                'tags' => $tags,
            ], static fn (mixed $value): bool => null !== $value));
        }
    }

    private function createCommentBy(User $author): void
    {
        PostCommentFactory::createOne(['post' => $this->createPost('Named comments'), 'author' => $author, 'content' => 'Hallo']);
    }

    private function commentToken(KernelBrowser $client, string $uri): string
    {
        return (string) $client->request(Request::METHOD_GET, $uri)->filter('input[name="_token"]')->first()->attr('value');
    }

    private function postCard(Crawler $crawler, string $title): Crawler
    {
        $cards = $crawler->filter('.col-lg-8 .card')->reduce(static fn (Crawler $node): bool => str_contains($node->text(), $title));
        self::assertGreaterThan(0, $cards->count(), sprintf('Expected a list card containing "%s".', $title));

        return $cards->first();
    }

    /**
     * @return list<string>
     */
    private function sidebarHeadings(Crawler $crawler): array
    {
        return $crawler->filter('.page-body .col-lg-4 .card-title')->each(static fn (Crawler $node): string => trim($node->text()));
    }
}
