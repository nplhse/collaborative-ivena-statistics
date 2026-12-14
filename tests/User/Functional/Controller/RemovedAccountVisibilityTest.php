<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Controller;

use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * A removed account outside the admin (ADR 052, section 2): no profile, not in the user directory, and its posts and
 * comments show "Deleted user" without username or id.
 */
#[ResetDatabase]
final class RemovedAccountVisibilityTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
    }

    public function testARemovedAccountHasNoProfile(): void
    {
        $removed = $this->removedAccount();
        $this->client->loginUser(UserFactory::new()->asParticipant()->create(['username' => 'bob']));

        $this->client->request(Request::METHOD_GET, '/explore/user/deleted-'.$removed->getId());

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheUserDirectoryLeavesOutRemovedAccounts(): void
    {
        $removed = $this->removedAccount();
        $this->client->loginUser(UserFactory::new()->asParticipant()->create(['username' => 'bob']));

        $this->client->request(Request::METHOD_GET, '/explore/user');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('>bob<', $html, 'the list renders its rows on the page');
        self::assertStringNotContainsString('deleted-'.$removed->getId(), $html);
    }

    public function testPostsAndCommentsOfARemovedAccountShowDeletedUser(): void
    {
        $author = UserFactory::createOne(['username' => 'alice', 'displayName' => 'Alice Example']);
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        $post = PostFactory::createOne(['title' => 'Release notes', 'slug' => 'release-notes', 'createdBy' => $author]);
        PostCommentFactory::createOne(['post' => $post, 'author' => $author, 'createdBy' => $author, 'content' => 'Thanks for the update.']);
        self::getContainer()->get(AccountRemover::class)->remove($author, AccountRemovalTrigger::Admin, $admin);
        $this->client->loginUser(UserFactory::new()->asParticipant()->create(['username' => 'bob']));

        $this->client->request(Request::METHOD_GET, '/blog/release-notes');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Thanks for the update.', $html);
        self::assertSelectorTextContains('[data-testid="comment-author-deleted"]', 'Deleted user');
        self::assertStringNotContainsString('deleted-'.$author->getId(), $html);
        self::assertStringNotContainsString('Alice Example', $html);
    }

    private function removedAccount(): User
    {
        $user = UserFactory::new()->asParticipant()->create(['username' => 'alice']);
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        self::getContainer()->get(AccountRemover::class)->remove($user, AccountRemovalTrigger::Admin, $admin);

        return $user;
    }
}
