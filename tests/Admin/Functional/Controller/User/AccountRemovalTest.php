<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller\User;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The admin action "Remove account" (ADR 052, #553). What the removal changes is in `AccountRemoverTest` (User,
 * integration); this covers the page, the confirmation by username and who may use it.
 */
#[ResetDatabase]
final class AccountRemovalTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
    }

    public function testTheDetailPageOffersTheRemovalForAnotherAccount(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create(['username' => 'admin']));

        $this->client->request(Request::METHOD_GET, \sprintf('/admin/user/%d', $alice->getId()));

        self::assertSelectorExists(\sprintf('a[href*="/admin/users/account-removal/%d"]', $alice->getId()));
    }

    public function testTheDetailPageDoesNotOfferTheRemovalOfTheOwnAccount(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        PasswordLogin::loginUser($this->client, $admin);

        $this->client->request(Request::METHOD_GET, \sprintf('/admin/user/%d', $admin->getId()));

        self::assertSelectorNotExists('a[href*="/admin/users/account-removal/"]');
    }

    public function testAWrongUsernameChangesNothing(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create(['username' => 'admin']));
        $this->client->request(Request::METHOD_GET, $this->url($alice));

        $this->client->submitForm('Remove account permanently', ['confirm_username' => 'Alice']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback', 'The username does not match.');
        self::assertFalse($this->reload($alice)->isDeleted());
    }

    public function testTheTypedUsernameRemovesTheAccount(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create(['username' => 'admin']));
        $this->client->request(Request::METHOD_GET, $this->url($alice));
        self::assertSelectorTextContains('h1', 'Remove account alice');

        $this->client->submitForm('Remove account permanently', ['confirm_username' => 'alice']);

        self::assertResponseRedirects();
        $stored = $this->reload($alice);
        self::assertTrue($stored->isDeleted());
        self::assertSame('deleted-'.$alice->getId(), $stored->getUsername());
    }

    public function testTheOwnerOfAHospitalIsRefusedWithoutAForm(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        HospitalFactory::createOne(['owner' => $alice, 'createdBy' => $admin]);
        PasswordLogin::loginUser($this->client, $admin);

        $this->client->request(Request::METHOD_GET, $this->url($alice));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="account-removal-refused"]', 'Transfer the ownership first');
        self::assertSelectorNotExists('input[name="confirm_username"]');
    }

    public function testTheOwnAccountCannotBeRemovedHere(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        PasswordLogin::loginUser($this->client, $admin);

        $this->client->request(Request::METHOD_GET, $this->url($admin));

        self::assertResponseStatusCodeSame(403);
    }

    public function testParticipantsCannotOpenThePage(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        PasswordLogin::loginUser($this->client, UserFactory::createOne(['username' => 'bob', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $this->client->request(Request::METHOD_GET, $this->url($alice));

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->reload($alice)->isDeleted());
    }

    private function url(User $user): string
    {
        return \sprintf('/admin/users/account-removal/%d', $user->getId());
    }

    private function reload(User $user): User
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $stored = $entityManager->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $stored);

        return $stored;
    }
}
