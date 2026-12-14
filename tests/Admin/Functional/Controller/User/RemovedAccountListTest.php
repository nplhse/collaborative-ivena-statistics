<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller\User;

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
 * Removed accounts in the admin user list (ADR 052): hidden unless the filter "Removed account" asks for them, and not
 * editable again.
 */
#[ResetDatabase]
final class RemovedAccountListTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        $this->client->loginUser($this->admin);
    }

    public function testTheListHidesRemovedAccounts(): void
    {
        $removed = $this->removedAccount();
        UserFactory::createOne(['username' => 'bob']);

        $this->client->request(Request::METHOD_GET, '/admin/user');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('bob', $html);
        self::assertStringNotContainsString('deleted-'.$removed->getId(), $html);
    }

    public function testTheFilterShowsOnlyRemovedAccounts(): void
    {
        $removed = $this->removedAccount();
        UserFactory::createOne(['username' => 'bob']);

        $this->client->request(Request::METHOD_GET, '/admin/user?filters[deletedAt]=not_null');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('deleted-'.$removed->getId(), $html);
        self::assertStringNotContainsString('>bob<', $html);
    }

    public function testARemovedAccountCannotBeEdited(): void
    {
        $removed = $this->removedAccount();

        $this->client->request(Request::METHOD_GET, \sprintf('/admin/user/%d', $removed->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(\sprintf('a[href$="/admin/user/%d/edit"]', $removed->getId()));

        $this->client->request(Request::METHOD_GET, \sprintf('/admin/user/%d/edit', $removed->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    private function removedAccount(): User
    {
        $user = UserFactory::createOne(['username' => 'alice']);
        self::getContainer()->get(AccountRemover::class)->remove($user, AccountRemovalTrigger::Admin, $this->admin);

        return $user;
    }
}
