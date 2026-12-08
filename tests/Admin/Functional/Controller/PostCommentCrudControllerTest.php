<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\PostComment;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Blog comments are read-only in the administration: admins can read and delete them, not write them.
 */
#[ResetDatabase]
final class PostCommentCrudControllerTest extends WebTestCase
{
    use Factories;

    /**
     * @return iterable<string, array{string}>
     */
    public static function blogPages(): iterable
    {
        yield 'comments' => ['/admin/post-comment'];
        yield 'tags' => ['/admin/post-tag'];
        yield 'categories' => ['/admin/post-category'];
    }

    #[DataProvider('blogPages')]
    public function testAPlainUserIsForbidden(string $url): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'blog-reader']));

        $client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheIndexNamesThePostAndTheAuthorButNotTheContent(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'blog-admin']));
        $this->comment();

        $crawler = $client->request(Request::METHOD_GET, '/admin/post-comment');

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('table tbody tr')->text();
        self::assertSame(
            ['Release notes', 'comment-author'],
            array_values(array_filter(['Release notes', 'comment-author', 'Thanks for the update'], static fn (string $value): bool => str_contains($row, $value))),
        );
    }

    public function testTheDetailShowsTheContentAndTheParentComment(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'blog-admin']));
        $parent = $this->comment();
        $reply = PostCommentFactory::createOne([
            'post' => $parent->getPost(),
            'parent' => $parent,
            'content' => 'Glad it helps',
            'createdAt' => new \DateTimeImmutable('2026-11-21 10:00:00'),
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/post-comment/'.$reply->getId());

        self::assertResponseIsSuccessful();
        $values = implode(' | ', $crawler->filter('.field-value')->each(static fn (Crawler $node): string => trim($node->text())));
        $expected = ['Glad it helps', 'Release notes', 'PostComment #'.$parent->getId(), '21.11.26 10:00'];
        self::assertSame($expected, array_values(array_filter($expected, static fn (string $value): bool => str_contains($values, $value))), $values);
    }

    /**
     * #2303: a comment whose author was deleted names "Deleted user" on the index and the detail page.
     */
    public function testACommentOfADeletedUserShowsDeletedUserAsAuthor(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'blog-admin']));
        $comment = $this->comment();
        // What the foreign key does when the account is deleted.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE post_comment SET author_id = NULL WHERE id = :id', ['id' => $comment->getId()]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $crawler = $client->request(Request::METHOD_GET, '/admin/post-comment');

        self::assertResponseIsSuccessful();
        $row = trim($crawler->filter('tbody tr')->first()->text());
        self::assertStringContainsString('Deleted user', $row);
        self::assertStringNotContainsString('—', $row);

        $crawler = $client->request(Request::METHOD_GET, '/admin/post-comment/'.$comment->getId());

        self::assertResponseIsSuccessful();
        $author = $crawler->filter('.field-group')->reduce(static fn (Crawler $node): bool => str_contains($node->text(), 'Author'));
        self::assertCount(1, $author);
        self::assertStringContainsString('Deleted user', $author->text());
    }

    #[DataProvider('writeActions')]
    public function testCommentsCannotBeWrittenInTheAdministration(string $suffix): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'blog-admin']));
        $comment = $this->comment();

        $client->request(Request::METHOD_GET, '/admin/post-comment/'.str_replace('{id}', (string) $comment->getId(), $suffix));

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writeActions(): iterable
    {
        yield 'new' => ['new'];
        yield 'edit' => ['{id}/edit'];
    }

    private function comment(): PostComment
    {
        return PostCommentFactory::createOne([
            'post' => PostFactory::createOne(['title' => 'Release notes']),
            'author' => UserFactory::createOne(['username' => 'comment-author', 'displayName' => null]),
            'content' => 'Thanks for the update',
            'createdAt' => new \DateTimeImmutable('2026-11-20 09:00:00'),
        ]);
    }
}
