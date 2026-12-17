<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller\Blog;

use App\Content\Domain\Entity\PostComment;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The admin action "Redact" on a blog comment (ADR 052, section 6). What the redaction changes in the audit log is in
 * `PostCommentRedactorTest` (Content, integration); this covers the page, the form and who may use it.
 */
#[ResetDatabase]
final class PostCommentRedactionTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
    }

    public function testTheDetailPageOffersTheRedaction(): void
    {
        $comment = $this->comment();
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_GET, '/admin/post-comment/'.$comment->getId());

        self::assertSelectorExists('a[href*="/admin/blog-comments/redaction/'.$comment->getId().'"]');
    }

    public function testTheRedactedTextIsStoredAndTheCommentShowsANote(): void
    {
        $comment = $this->comment();
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());
        $this->client->request(Request::METHOD_GET, $this->url($comment));
        self::assertSelectorTextContains('h1', 'Redact blog comment');
        self::assertSelectorTextSame('textarea[name="comment_redaction[text]"]', 'Great post. Call me at 0171 5550123.');

        $this->client->submitForm('Redact comment', [
            'comment_redaction[text]' => 'Great post.',
            'comment_redaction[reason]' => 'contact_details',
        ]);

        self::assertResponseRedirects();
        $stored = $this->reload($comment);
        self::assertSame('Great post.', $stored->getContent());
        self::assertNotNull($stored->getRedactedAt());

        $this->client->request(Request::METHOD_GET, '/blog/'.$stored->getPost()?->getSlug());
        self::assertSelectorTextContains('[data-testid="comment-redacted-note"]', 'Redacted by an administrator.');
    }

    public function testAReasonIsRequired(): void
    {
        $comment = $this->comment();
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());
        $this->client->request(Request::METHOD_GET, $this->url($comment));

        $this->client->submitForm('Redact comment', ['comment_redaction[text]' => 'Great post.']);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reload($comment)->getRedactedAt());
    }

    public function testParticipantsCannotOpenThePage(): void
    {
        $comment = $this->comment();
        PasswordLogin::loginUser($this->client, UserFactory::new()->asParticipant()->create());

        $this->client->request(Request::METHOD_GET, $this->url($comment));

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnUnknownCommentIsNotFound(): void
    {
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_GET, '/admin/blog-comments/redaction/999999');

        self::assertResponseStatusCodeSame(404);
    }

    private function comment(): PostComment
    {
        $author = UserFactory::createOne();

        return PostCommentFactory::createOne([
            'content' => 'Great post. Call me at 0171 5550123.',
            'author' => $author,
            'createdBy' => $author,
            'post' => PostFactory::createOne(['createdBy' => $author]),
        ]);
    }

    private function url(PostComment $comment): string
    {
        return '/admin/blog-comments/redaction/'.$comment->getId();
    }

    private function reload(PostComment $comment): PostComment
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $stored = $entityManager->find(PostComment::class, $comment->getId());
        self::assertInstanceOf(PostComment::class, $stored);

        return $stored;
    }
}
