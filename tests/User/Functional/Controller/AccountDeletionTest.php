<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\RateLimit\DeniesRateLimiter;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use App\User\Infrastructure\Repository\UserRepository;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorSecretCipher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * "Delete account" in the account settings (#1575, ADR 052): the confirmation by password, second factor and username,
 * the refusals, and the end of the session. What the removal changes is in `AccountRemoverTest` (integration).
 */
#[ResetDatabase]
final class AccountDeletionTest extends WebTestCase
{
    use DeniesRateLimiter;

    private const string URL = '/settings/account/delete';

    private const string SECRET = 'JBSWY3DPEHPK3PXP';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->client->getContainer()->get('cache.rate_limiter')->clear();
    }

    public function testTheAccountPageLinksToTheDeletion(): void
    {
        PasswordLogin::loginUser($this->client, $this->createUser());

        $this->client->request(Request::METHOD_GET, '/settings/account');

        self::assertSelectorExists('[data-testid="settings-section-delete-account"] a[href="'.self::URL.'"]');
    }

    /** #2455: the deletion needs a recent sign-in; an older one confirms the password on the login page first. */
    public function testAnOlderSignInConfirmsThePasswordFirst(): void
    {
        PasswordLogin::loginUser($this->client, $this->createUser(), Clock::get()->now()->modify('-2 hours -1 second'));

        $this->client->request(Request::METHOD_GET, self::URL);

        self::assertResponseRedirects('/login');
    }

    public function testThePageListsWhatIsRemovedAndWhatStays(): void
    {
        PasswordLogin::loginUser($this->client, $this->createUser());

        $this->client->request(Request::METHOD_GET, self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="account-deletion-safety"]', 'Please confirm');
        // The username comes first, the button opens a confirmation modal that submits the form (as the key change).
        $fields = $this->client->getCrawler()->filter('#account-deletion-form input:not([type="hidden"])')->each(
            static fn ($node): string => (string) $node->attr('name'),
        );
        self::assertSame(['settings_account_deletion[confirmUsername]', 'settings_account_deletion[currentPassword]'], $fields);
        self::assertSelectorExists('button[type="button"][data-bs-target="#account-deletion-modal"]');
        self::assertSelectorExists('#account-deletion-modal button[type="submit"][form="account-deletion-form"]');
        self::assertCount(4, $this->client->getCrawler()->filter('[data-testid="account-deletion-removed"] li'));
        self::assertCount(3, $this->client->getCrawler()->filter('[data-testid="account-deletion-kept"] li'));
        self::assertSelectorExists('input[name="settings_account_deletion[currentPassword]"]');
        self::assertSelectorExists('input[name="settings_account_deletion[confirmUsername]"]');
        self::assertSelectorNotExists('input[name="settings_account_deletion[code]"]');
    }

    public function testTheCorrectConfirmationRemovesTheAccountAndEndsTheSession(): void
    {
        $alice = $this->createUser();
        PasswordLogin::loginUser($this->client, $alice);
        $this->client->request(Request::METHOD_GET, self::URL);

        $this->submit(['currentPassword' => 'password', 'confirmUsername' => 'alice']);

        self::assertResponseRedirects('/');
        $stored = $this->reload($alice);
        self::assertTrue($stored->isDeleted());
        self::assertSame('deleted-'.$alice->getId(), $stored->getUsername());

        $entry = $this->entityManager()->getRepository(AuditEntry::class)->findOneBy(['entityClass' => User::class, 'entityId' => (string) $alice->getId(), 'action' => 'update']);
        self::assertInstanceOf(AuditEntry::class, $entry);
        self::assertSame(AuditEntry::INTENT_USER_ACCOUNT_REMOVED, $entry->getMetadata()['intent'] ?? null);
        self::assertSame(AccountRemovalTrigger::Self->value, $entry->getMetadata()['intent_metadata']['trigger'] ?? null);
        self::assertSame($alice->getId(), $entry->getActor()?->getId());

        // Without a published homepage, `/` leads on to the login page, which shows the message.
        $this->client->followRedirect();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert', 'Your account was deleted.');

        // Signed out: the settings ask for a sign-in again.
        $this->client->request(Request::METHOD_GET, '/settings/account');
        self::assertResponseRedirects('/login');
    }

    public function testAWrongPasswordOrUsernameChangesNothing(): void
    {
        $alice = $this->createUser();
        PasswordLogin::loginUser($this->client, $alice);
        $this->client->request(Request::METHOD_GET, self::URL);

        $this->submit(['currentPassword' => 'wrong', 'confirmUsername' => 'alicia']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#account-deletion-form', 'The password is not correct.');
        self::assertSelectorTextContains('#account-deletion-form', 'The username does not match.');
        self::assertFalse($this->reload($alice)->isDeleted());
    }

    public function testTheSecondFactorIsAskedForAndChecked(): void
    {
        $alice = $this->createUserWithTwoFactor();
        PasswordLogin::loginUser($this->client, $alice);
        $this->client->request(Request::METHOD_GET, self::URL);
        $current = TOTP::createFromSecret(self::SECRET, Clock::get())->now();

        $this->submit(['currentPassword' => 'password', 'code' => '000000' === $current ? '111111' : '000000', 'confirmUsername' => 'alice']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#account-deletion-form', 'The code is not correct.');
        self::assertFalse($this->reload($alice)->isDeleted());

        $this->submit(['currentPassword' => 'password', 'code' => 'ABCDEFGHJK', 'confirmUsername' => 'alice']);
        self::assertResponseRedirects('/');
        self::assertTrue($this->reload($alice)->isDeleted());
    }

    public function testTooManyAttemptsAreRefused(): void
    {
        $alice = $this->createUser();
        PasswordLogin::loginUser($this->client, $alice);
        // The replaced limiter only lives as long as the kernel, so the client must not reboot it between requests.
        $this->client->disableReboot();
        $this->denyRateLimiter('limiter.account_deletion_attempt', (string) $alice->getId());
        $this->client->request(Request::METHOD_GET, self::URL);

        $this->submit(['currentPassword' => 'password', 'confirmUsername' => 'alice']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#account-deletion-form', 'Too many attempts.');
        self::assertFalse($this->reload($alice)->isDeleted());
    }

    public function testAFailedRemovalChangesNothingAndSaysSo(): void
    {
        $alice = $this->createUser();
        PasswordLogin::loginUser($this->client, $alice);
        // The replaced remover only lives as long as the kernel, so the client must not reboot it between requests.
        $this->client->disableReboot();
        $container = self::getContainer();
        $container->set(AccountRemover::class, new AccountRemover(
            $container->get(ManagerRegistry::class),
            $container->get(EntityManagerInterface::class),
            $container->get(UserRepository::class),
            $container->get(AuditContext::class),
            $container->get(UserPasswordHasherInterface::class),
            $container->get(ClockInterface::class),
            [new class implements AccountRemovalParticipantInterface {
                public function key(): string
                {
                    return 'failing';
                }

                public function removeForAccount(RemovedAccount $account): array
                {
                    throw new \RuntimeException('Disk full.');
                }
            }],
        ));
        $this->client->request(Request::METHOD_GET, self::URL);

        $this->submit(['currentPassword' => 'password', 'confirmUsername' => 'alice']);

        self::assertResponseRedirects(self::URL);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Your account could not be deleted. Nothing was changed.');
        self::assertFalse($this->reload($alice)->isDeleted());
    }

    public function testTheOwnerOfAHospitalIsRefusedWithoutAForm(): void
    {
        $alice = $this->createUser();
        HospitalFactory::createOne(['owner' => $alice, 'createdBy' => $alice]);
        PasswordLogin::loginUser($this->client, $alice);

        $this->client->request(Request::METHOD_GET, self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="account-deletion-refused"]', 'responsible person of a hospital');
        self::assertSelectorNotExists('#account-deletion-form');

        $this->client->request(Request::METHOD_POST, self::URL, ['settings_account_deletion' => ['currentPassword' => 'password', 'confirmUsername' => 'alice']]);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->reload($alice)->isDeleted());
    }

    public function testTheLastAdministratorIsRefused(): void
    {
        PasswordLogin::loginUser($this->client, UserFactory::new()->asAdmin()->create(['username' => 'admin']));

        $this->client->request(Request::METHOD_GET, self::URL);

        self::assertSelectorTextContains('[data-testid="account-deletion-refused"]', 'You are the last administrator.');
    }

    public function testAnonymousVisitorsAreSentToTheSignIn(): void
    {
        $this->client->request(Request::METHOD_GET, self::URL);

        self::assertResponseRedirects('/login');
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(array $values): void
    {
        $form = $this->client->getCrawler()->filter('#account-deletion-form')->form();
        $this->client->submit($form, array_combine(
            array_map(static fn (string $field): string => 'settings_account_deletion['.$field.']', array_keys($values)),
            $values,
        ));
    }

    private function createUser(): User
    {
        return UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test', 'isVerified' => true]);
    }

    private function createUserWithTwoFactor(): User
    {
        $user = $this->createUser();
        $user->enableTotpAuthentication(
            self::getContainer()->get(TwoFactorSecretCipher::class)->encrypt(self::SECRET),
            self::SECRET,
            // Lowest bcrypt cost: the default cost makes every hash and every check take about 0.25 s.
            [password_hash('ABCDEFGHJK', \PASSWORD_BCRYPT, ['cost' => 4])],
            new \DateTimeImmutable('2026-11-22 12:00:00'),
        );
        $this->entityManager()->flush();

        return $user;
    }

    private function reload(User $user): User
    {
        $this->entityManager()->clear();
        $stored = $this->entityManager()->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $stored);

        return $stored;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
