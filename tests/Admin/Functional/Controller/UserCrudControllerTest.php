<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Admin\UI\Http\Controller\User\UserCrudController;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\User\Application\AdministrativeUser\AdministrativeUserService;
use App\User\Application\AdministrativeUser\UserNotDeletableException;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class UserCrudControllerTest extends WebTestCase
{
    use Factories;
    use MailerAssertionsTrait;

    public function testAdminCanDisableUser(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'target-user']);

        $this->submitEdit($client, $target, fn (Form $form) => $this->checkbox($form, 'User[isEnabled]')->untick());

        self::assertResponseRedirects();
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertFalse($target->isEnabled());
    }

    public function testAdminCanReenableUser(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'target-user', 'isEnabled' => false]);

        $this->submitEdit($client, $target, fn (Form $form) => $this->checkbox($form, 'User[isEnabled]')->tick());

        self::assertResponseRedirects();
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertTrue($target->isEnabled());
    }

    #[DataProvider('deleteOffers')]
    public function testDeleteIsOfferedOnlyForUsersWithoutOwnedHospitals(bool $ownsHospital, string $page, bool $offered): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'target-user']);
        if ($ownsHospital) {
            HospitalFactory::createOne(['owner' => $target, 'name' => 'Owned Hospital']);
        }

        $crawler = $client->request(Request::METHOD_GET, '/admin/user/'.$target->getId().$page);

        self::assertResponseIsSuccessful();
        self::assertSame($offered, $crawler->filter('a.action-delete, button.action-delete')->count() > 0);
    }

    /**
     * @return iterable<string, array{bool, string, bool}>
     */
    public static function deleteOffers(): iterable
    {
        yield 'detail, no owned hospital' => [false, '', true];
        yield 'edit form, no owned hospital' => [false, '/edit', true];
        yield 'detail, owns a hospital' => [true, '', false];
        yield 'edit form, owns a hospital' => [true, '/edit', false];
    }

    public function testAdminCanDeleteUserWithoutBlockingReferences(): void
    {
        $client = $this->createAdminClient();
        $targetId = UserFactory::createOne(['username' => 'unused-user', 'email' => 'unused-user@example.test'])->getId();
        $token = $this->deleteTokenFromIndex($client);
        $client->followRedirects();

        $client->request(Request::METHOD_POST, '/admin/user/'.$targetId.'/delete', ['token' => $token]);

        self::assertResponseIsSuccessful();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(self::getContainer()->get(UserRepository::class)->find($targetId));
        // The admin delete runs the same erasure as `app:user:delete` (ADR 052, section 7, #2501).
        $connection = self::getContainer()->get(Connection::class);
        $audit = (string) $connection->fetchOne("SELECT string_agg(changes::text || ' ' || COALESCE(metadata::text, ''), ' ') FROM audit_log");
        self::assertStringNotContainsString('unused-user', $audit);
        self::assertSame(
            ['source' => 'easyadmin', 'user_id' => $targetId],
            json_decode((string) $connection->fetchOne("SELECT metadata::jsonb -> 'intent_metadata' FROM audit_log WHERE intent = 'user.admin.deleted'"), true),
        );
    }

    /** A refusal of the service (here a reference added after the checks) keeps the account and shows why. */
    public function testARefusalOfTheDeleteKeepsTheAccount(): void
    {
        $client = $this->createAdminClient();
        $targetId = UserFactory::createOne(['username' => 'unused-user'])->getId();
        $token = $this->deleteTokenFromIndex($client);
        // A fresh container, so the service can be replaced; the session with the sign-in and the token stays.
        $client->getKernel()->shutdown();
        $client->getKernel()->boot();
        $client->disableReboot();
        $client->followRedirects();
        $refusing = $this->createStub(AdministrativeUserService::class);
        $refusing->method('history')->willReturn([]);
        $refusing->method('delete')->willThrowException(UserNotDeletableException::referenced());
        self::getContainer()->set(AdministrativeUserService::class, $refusing);

        $client->request(Request::METHOD_POST, '/admin/user/'.$targetId.'/delete', ['token' => $token]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(UserNotDeletableException::REFERENCED, (string) $client->getResponse()->getContent());
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertInstanceOf(User::class, self::getContainer()->get(UserRepository::class)->find($targetId));
    }

    /** ADR 052, section 7: an account with history is removed, not deleted; the list offers no delete at all. */
    public function testDeleteIsNotOfferedForAnAccountWithHistoryNorInTheList(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'importer']);
        HospitalFactory::createOne(['owner' => null, 'createdBy' => $target, 'name' => 'Created Hospital']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/user/'.$target->getId());
        self::assertCount(0, $crawler->filter('a.action-delete, button.action-delete'));

        $crawler = $client->request(Request::METHOD_GET, '/admin/user');
        self::assertCount(0, $crawler->filter('a.action-delete, button.action-delete'));
    }

    public function testDeletingAnAccountWithHistoryKeepsIt(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'importer']);
        HospitalFactory::createOne(['owner' => null, 'createdBy' => $target, 'name' => 'Created Hospital']);
        $targetId = $target->getId();
        $token = $this->deleteTokenFromIndex($client);
        $client->followRedirects();

        $client->request(Request::METHOD_POST, '/admin/user/'.$targetId.'/delete', ['token' => $token]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'The account has history');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNotNull(self::getContainer()->get(UserRepository::class)->find($targetId));
    }

    public function testDeletingUserWhoOwnsHospitalDoesNotRemoveUserOrHospital(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'owner-user']);
        $hospitalId = HospitalFactory::createOne(['owner' => $target, 'name' => 'Owned Hospital'])->getId();
        $targetId = $target->getId();
        $token = $this->deleteTokenFromIndex($client);
        $client->followRedirects();

        $client->request(Request::METHOD_POST, '/admin/user/'.$targetId.'/delete', ['token' => $token]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'This account cannot be deleted while hospitals or other records still reference it.',
            (string) $client->getResponse()->getContent(),
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertInstanceOf(User::class, self::getContainer()->get(UserRepository::class)->find($targetId));
        $reloadedHospital = self::getContainer()->get(HospitalRepository::class)->find($hospitalId);
        self::assertInstanceOf(Hospital::class, $reloadedHospital);
        self::assertSame($targetId, $reloadedHospital->getOwner()?->getId());
    }

    public function testAdminCannotDisableOwnAccount(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'self-admin']);
        $client->loginUser($admin);

        $this->submitEdit($client, $admin, fn (Form $form) => $this->checkbox($form, 'User[isEnabled]')->untick());

        self::assertResponseStatusCodeSame(500);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertTrue(self::getContainer()->get(UserRepository::class)->find($admin->getId())?->isEnabled());
    }

    public function testNonAdminUserGetsForbiddenOnUserIndex(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['username' => 'regular-user']));

        $client->request(Request::METHOD_GET, '/admin/user');

        self::assertResponseStatusCodeSame(403);
    }

    public function testGrantingParticipantRoleSendsWelcomeEmail(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'new-participant', 'roles' => [UserRole::USER]]);

        $this->submitEdit($client, $target, fn (Form $form) => $this->selectRoles($form, [UserRole::USER, UserRole::PARTICIPANT]));

        self::assertResponseRedirects();
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertContains(UserRole::PARTICIPANT, $target->getRoles());
        self::assertCount(1, $this->welcomeEmails());
    }

    public function testSavingAlreadyActiveParticipantDoesNotResendWelcomeEmail(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'participant', 'roles' => [UserRole::USER, UserRole::PARTICIPANT]]);

        $this->submitEdit($client, $target, fn (Form $form) => $this->selectRoles($form, [UserRole::USER, UserRole::PARTICIPANT]));

        self::assertResponseRedirects();
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertContains(UserRole::PARTICIPANT, $target->getRoles());
        self::assertCount(0, $this->welcomeEmails());
    }

    public function testCreatingUserAsParticipantSendsWelcomeEmail(): void
    {
        $client = $this->createAdminClient();
        $form = $client->request(Request::METHOD_GET, '/admin/user/new')->selectButton('Create')->form([
            'User[username]' => 'created-participant',
            'User[email]' => 'created-participant@example.test',
            'User[password]' => 'password',
        ]);
        $this->selectRoles($form, [UserRole::USER, UserRole::PARTICIPANT]);

        $client->submit($form);

        self::assertResponseRedirects();
        self::assertCount(1, $this->welcomeEmails());
    }

    public function testAdminCannotSaveUsernameWithInternalWhitespace(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'target-user']);

        $this->submitEdit($client, $target, static fn (Form $form) => $form['User[username]']->setValue('invalid name'));

        self::assertResponseIsUnprocessable();
        self::assertStringContainsString(
            'Please use letters and numbers. Periods, underscores, and hyphens are fine, but spaces are not.',
            (string) $client->getResponse()->getContent(),
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame('target-user', self::getContainer()->get(UserRepository::class)->find($target->getId())?->getUsername());
    }

    public function testVerifyingUserOnEditKeepsOriginalPassword(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'unverified-user', 'isVerified' => false, 'password' => 'original-password']);

        $this->submitEdit($client, $target, fn (Form $form) => $this->checkbox($form, 'User[isVerified]')->tick());

        self::assertResponseRedirects();
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertTrue($target->isVerified());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($target, 'original-password'));
    }

    public function testUpdatingUserWithoutSubmittedPasswordDoesNotRehashExistingHash(): void
    {
        $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'unverified-user', 'isVerified' => false, 'password' => 'original-password']);
        $originalHash = $target->getPassword();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $managedUser = $entityManager->find(User::class, $target->getId());
        self::assertInstanceOf(User::class, $managedUser);
        $managedUser->setIsVerified(true);

        self::getContainer()->get(UserCrudController::class)->updateEntity($entityManager, $managedUser);

        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertTrue($target->isVerified());
        self::assertSame($originalHash, $target->getPassword());
    }

    public function testChangingPasswordOnEditRehashesWhenANewPasswordIsSubmitted(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'target-user', 'password' => 'original-password']);

        $this->submitEdit($client, $target, static fn (Form $form) => $form['User[password]']->setValue('new-password'));

        self::assertResponseRedirects();
        \Zenstruck\Foundry\Persistence\refresh($target);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertSame(
            [false, true],
            [$hasher->isPasswordValid($target, 'original-password'), $hasher->isPasswordValid($target, 'new-password')],
        );
    }

    #[DataProvider('displayNames')]
    public function testAdminCanSetAndClearDisplayName(string $input, ?string $expected): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'target-user', 'displayName' => 'Old Name']);

        $this->submitEdit($client, $target, static fn (Form $form) => $form['User[displayName]']->setValue($input));

        self::assertResponseRedirects();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame($expected, self::getContainer()->get(UserRepository::class)->find($target->getId())?->getDisplayName());
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function displayNames(): iterable
    {
        yield 'set, whitespace collapsed' => ['  Ada   Admin ', 'Ada Admin'];
        yield 'cleared' => ['', null];
    }

    public function testEmptyValuesShowAMutedDashInsteadOfANullBadge(): void
    {
        $client = $this->createAdminClient();
        UserFactory::createOne(['username' => 'no-display-name', 'displayName' => null]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/user');

        self::assertResponseIsSuccessful();
        $cell = $crawler->filter('tbody tr')
            ->reduce(static fn ($row): bool => str_contains($row->text(), 'no-display-name'))
            ->filter('td[data-column="displayName"]');
        self::assertCount(1, $cell);
        self::assertSame('—', trim($cell->text()));
        self::assertCount(1, $cell->filter('span.text-secondary'));
        self::assertCount(0, $cell->filter('.badge'));
    }

    public function testUserIndexOmitsSecondaryColumns(): void
    {
        $client = $this->createAdminClient();

        $crawler = $client->request(Request::METHOD_GET, '/admin/user');

        self::assertResponseIsSuccessful();
        $headerText = implode(' | ', $crawler->filter('table thead th')->each(static fn ($node): string => trim($node->text())));
        self::assertStringContainsString('Username', $headerText);
        self::assertStringContainsString('Email', $headerText);
        self::assertStringContainsString('Roles', $headerText);
        self::assertStringNotContainsString('Locale', $headerText);
        self::assertStringNotContainsString('Monthly submission reminder', $headerText);
        self::assertStringNotContainsString('Owned hospitals', $headerText);
        self::assertStringNotContainsString('Is Verified', $headerText);
        self::assertStringNotContainsString('Credentials Expired', $headerText);
    }

    public function testUserDetailShowsTimestampsOwnedHospitalsAndAccessGrants(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'detail-user']);
        HospitalFactory::createOne(['owner' => $target, 'name' => 'Owned Detail Hospital']);
        $grantedHospital = HospitalFactory::createOne([
            'name' => 'Granted Detail Hospital',
            'owner' => UserFactory::createOne(['username' => 'other-owner']),
        ]);
        HospitalAccessGrantFactory::createOne(['user' => $target, 'hospital' => $grantedHospital]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/user/'.$target->getId());

        self::assertResponseIsSuccessful();
        $body = $crawler->text();
        self::assertStringContainsString($target->getCreatedAt()->format('d.m.Y H:i'), $body);
        self::assertStringContainsString('Owned Detail Hospital', $body);
        self::assertStringContainsString('Granted Detail Hospital', $body);
        self::assertStringContainsString('Access grants', $body);
        self::assertSelectorExists('a.action-accessGrants');
    }

    public function testUserEditDoesNotExposeTimestampInputs(): void
    {
        $client = $this->createAdminClient();
        $target = UserFactory::createOne(['username' => 'target-user']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/user/'.$target->getId().'/edit');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name="User[createdAt]"]'));
        self::assertCount(0, $crawler->filter('[name="User[updatedAt]"]'));
        self::assertSelectorExists('input[name="User[username]"]');
    }

    private function createAdminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'user-admin']));

        return $client;
    }

    /**
     * Opens the edit form of the user, lets the test change it and submits it.
     *
     * @param \Closure(Form): mixed $change
     */
    private function submitEdit(KernelBrowser $client, User $user, \Closure $change): void
    {
        $crawler = $client->request(Request::METHOD_GET, '/admin/user/'.$user->getId().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Save changes')->form();
        $change($form);

        $client->submit($form);
    }

    private function checkbox(Form $form, string $name): ChoiceFormField
    {
        $field = $form->get($name);
        self::assertInstanceOf(ChoiceFormField::class, $field);

        return $field;
    }

    /**
     * @param list<string> $roles
     */
    private function selectRoles(Form $form, array $roles): void
    {
        $field = $form->get('User[roles]');
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->setValue($roles);
    }

    /**
     * @return list<Email>
     */
    private function welcomeEmails(): array
    {
        return array_values(array_filter(
            self::getMailerMessages(),
            static fn (object $message): bool => $message instanceof Email
                && 1 === preg_match('/Welcome to|Willkommen bei/', (string) $message->getSubject()),
        ));
    }

    /** The token of the delete dialog as EasyAdmin renders it, so a change of its token ID shows up here. */
    private function deleteTokenFromIndex(KernelBrowser $client): string
    {
        $crawler = $client->request(Request::METHOD_GET, '/admin/user');
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value');
    }
}
