<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Hospitals;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\RateLimit\DeniesRateLimiter;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorSecretCipher;
use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Pages of the removal of a hospital's data (#1539): the danger zone on the hospital edit pages, for the responsible
 * person and administrators, and the page that follows a run, for the person who started it and administrators.
 * Both confirm with the hospital name, their current password and, when the second factor is on, a code (#2515).
 * The removal itself is covered by HospitalDataRemovalTest; here the test transport runs it within the request.
 */
#[ResetDatabase]
#[Group('materialized-view')]
final class HospitalDataRemovalControllerTest extends WebTestCase
{
    use DeniesRateLimiter;
    use EncounterTestFixtures;
    use Factories;

    private const string SECRET = 'JBSWY3DPEHPK3PXP';

    private KernelBrowser $client;

    private User $owner;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->getContainer()->get('cache.rate_limiter')->clear();
        $this->owner = $this->user();
        $this->hospital = $this->hospital($this->owner);
        // One permission, so the preview has a row: "Allocations and permissions", Permissions 1.
        $this->hospitalGrant($this->hospital, $this->user());
    }

    public function testPageShowsWhatIsRemovedAndAsksForTheHospitalName(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="hospital-data-removal-preview"] [data-step-key="allocation"]', 'Permissions: 1');
        self::assertSelectorTextContains('[data-test="hospital-data-removal-keeps"]', 'marked as not participating');
        self::assertSelectorExists('[data-test="hospital-data-removal-safety"] input[name="hospital_data_removal[confirmName]"]');
        self::assertSelectorExists('[data-test="hospital-data-removal-safety"] input[type="password"][name="hospital_data_removal[currentPassword]"]');
        self::assertSelectorNotExists('input[name="hospital_data_removal[code]"]');
        self::assertSelectorExists('[data-test="hospital-data-removal-safety"] button[data-bs-target="#hospital-data-removal-modal"][data-hospital-data-removal-target="submit"]');
        self::assertSelectorExists('[data-test="hospital-data-removal-modal"] button[type="submit"][form="hospital-data-removal-form"]');
        self::assertSame((string) $this->hospital->getName(), $crawler->filter('[data-controller="hospital-data-removal"]')->attr('data-hospital-data-removal-hospital-name-value'));
        self::assertSelectorTextContains('a[href="'.$this->url().'"]', 'Data deletion');
    }

    public function testOnlyTheResponsiblePersonAndAdministratorsMayRemoveTheData(): void
    {
        PasswordLogin::loginUser($this->client, $this->user());
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        PasswordLogin::loginUser($this->client, $this->admin());
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertResponseIsSuccessful();
    }

    /** #2455: the page opens, but the removal needs a recent sign-in; an older one confirms the password first. */
    public function testAnOlderSignInConfirmsThePasswordBeforeTheRemoval(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner, Clock::get()->now()->modify('-2 hours -1 second'));
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="hospital_data_removal"]')->form();
        $form['hospital_data_removal[confirmName]'] = (string) $this->hospital->getName();
        $form['hospital_data_removal[currentPassword]'] = 'password';

        $this->client->submit($form);

        self::assertResponseRedirects('/login');
        self::assertNull($this->connection()->fetchOne('SELECT data_removal_requested_at FROM hospital WHERE id = ?', [$this->hospital->getId()]));
    }

    public function testWrongHospitalNameChangesNothing(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner);
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="hospital_data_removal"]')->form();
        $form['hospital_data_removal[confirmName]'] = 'Another hospital';
        $form['hospital_data_removal[currentPassword]'] = 'password';

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="hospital_data_removal"]', 'The name does not match this hospital.');
        self::assertNull($this->connection()->fetchOne('SELECT data_removal_requested_at FROM hospital WHERE id = ?', [$this->hospital->getId()]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM hospital_data_removal_run'));
    }

    public function testAWrongOrMissingPasswordChangesNothing(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner);
        $this->client->request(Request::METHOD_GET, $this->url());

        $this->submit(['confirmName' => (string) $this->hospital->getName(), 'currentPassword' => 'wrong']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="hospital_data_removal"]', 'The password is not correct.');
        $this->assertNothingQueued();

        $this->submit(['confirmName' => (string) $this->hospital->getName(), 'currentPassword' => '']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertNothingQueued();
    }

    public function testWithTheSecondFactorOnACodeIsAskedForAndChecked(): void
    {
        $this->enableTwoFactor($this->owner);
        PasswordLogin::loginUser($this->client, $this->owner);
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertSelectorExists('[data-test="hospital-data-removal-safety"] input[name="hospital_data_removal[code]"]');
        $name = (string) $this->hospital->getName();

        $this->submit(['confirmName' => $name, 'currentPassword' => 'password', 'code' => '']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertNothingQueued();

        $current = TOTP::createFromSecret(self::SECRET)->now();
        $this->submit(['confirmName' => $name, 'currentPassword' => 'password', 'code' => '000000' === $current ? '111111' : '000000']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="hospital_data_removal"]', 'The code is not correct.');
        $this->assertNothingQueued();

        $this->submit(['confirmName' => $name, 'currentPassword' => 'password', 'code' => TOTP::createFromSecret(self::SECRET)->now()]);
        $runId = (int) $this->connection()->fetchOne('SELECT id FROM hospital_data_removal_run');
        self::assertResponseRedirects('/hospitals/data-removal/'.$runId);
    }

    public function testTooManyAttemptsAreRefused(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner);
        // The replaced limiter only lives as long as the kernel, so the client must not reboot it between requests.
        $this->client->disableReboot();
        $this->denyRateLimiter('limiter.account_deletion_attempt', (string) $this->owner->getId());
        $this->client->request(Request::METHOD_GET, $this->url());

        $this->submit(['confirmName' => (string) $this->hospital->getName(), 'currentPassword' => 'password']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="hospital_data_removal"]', 'Too many attempts.');
        $this->assertNothingQueued();
    }

    public function testAdministratorsConfirmWithTheirOwnPasswordAndCode(): void
    {
        $admin = $this->admin();
        $this->enableTwoFactor($admin);
        PasswordLogin::loginUser($this->client, $admin);
        $this->client->request(Request::METHOD_GET, $this->url());
        $name = (string) $this->hospital->getName();

        $this->submit(['confirmName' => $name, 'currentPassword' => 'wrong', 'code' => TOTP::createFromSecret(self::SECRET)->now()]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="hospital_data_removal"]', 'The password is not correct.');
        $this->assertNothingQueued();

        $this->submit(['confirmName' => $name, 'currentPassword' => 'password', 'code' => 'ABCDEFGHJK']);
        $runId = (int) $this->connection()->fetchOne('SELECT id FROM hospital_data_removal_run');
        self::assertResponseRedirects('/hospitals/data-removal/'.$runId);
    }

    public function testABackupCodeConfirmsOnlyOnce(): void
    {
        $admin = $this->admin();
        $this->enableTwoFactor($admin);
        PasswordLogin::loginUser($this->client, $admin);
        $this->client->request(Request::METHOD_GET, $this->url());
        $name = (string) $this->hospital->getName();

        $this->submit(['confirmName' => $name, 'currentPassword' => 'password', 'code' => 'ABCDEFGHJK']);
        $runId = (int) $this->connection()->fetchOne('SELECT id FROM hospital_data_removal_run');
        self::assertResponseRedirects('/hospitals/data-removal/'.$runId);

        // The removal has finished and the form is offered again; the same backup code no longer confirms.
        $this->client->request(Request::METHOD_GET, $this->url());
        $this->submit(['confirmName' => $name, 'currentPassword' => 'password', 'code' => 'ABCDEFGHJK']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="hospital_data_removal"]', 'The code is not correct.');
        self::assertSame([$runId], array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM hospital_data_removal_run')));
    }

    public function testResponsiblePersonRemovesTheDataAndFollowsTheSteps(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner);
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="hospital_data_removal"]')->form();
        $form['hospital_data_removal[confirmName]'] = (string) $this->hospital->getName();
        $form['hospital_data_removal[currentPassword]'] = 'password';

        $this->client->submit($form);

        $runId = (int) $this->connection()->fetchOne('SELECT id FROM hospital_data_removal_run');
        self::assertResponseRedirects('/hospitals/data-removal/'.$runId);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'The removal has started.');
        self::assertSelectorTextContains('[data-test="hospital-data-removal-status"]', 'Finished');
        self::assertSelectorTextContains('[data-test="hospital-data-removal-hint"]', 'All data of the hospital was removed.');
        self::assertSelectorTextContains('[data-step-key="allocation"]', 'Permissions: 1');
        self::assertSelectorTextContains('[data-step-key="kpi"]', 'Nothing to remove');
        self::assertSelectorNotExists('[data-test="hospital-data-removal-steps"] [data-step-status]:not([data-step-status="completed"])');
        self::assertSelectorExists('[data-test="hospital-data-removal-progress"][data-removal-final="true"]');

        $hospital = $this->connection()->fetchAssociative('SELECT owner_id, is_participating, data_removed_at FROM hospital WHERE id = ?', [$this->hospital->getId()]);
        self::assertSame(['owner_id' => null, 'is_participating' => false], ['owner_id' => $hospital['owner_id'] ?? null, 'is_participating' => $hospital['is_participating'] ?? null]);
        self::assertNotNull($hospital['data_removed_at'] ?? null);

        $notification = $this->connection()->fetchAssociative("SELECT recipient_id, action_route, parameters FROM notification WHERE type = 'hospital_data_removal.finished'");
        self::assertIsArray($notification);
        self::assertSame($this->owner->getId(), $notification['recipient_id']);
        self::assertSame('app_hospital_data_removal_run', $notification['action_route']);
        self::assertSame(['hospitalName' => (string) $this->hospital->getName(), 'outcome' => 'completed'], json_decode((string) $notification['parameters'], true));

        // The responsible person no longer has the hospital, but still follows the run.
        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId.'/progress');
        self::assertResponseIsSuccessful();
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        PasswordLogin::loginUser($this->client, $this->admin());
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertSelectorTextContains('[data-test="hospital-data-removal-last"]', 'The data of this hospital was removed on');
        self::assertSelectorExists('[data-test="hospital-data-removal-last"] a[href="/hospitals/data-removal/'.$runId.'"]');
        self::assertSelectorTextContains('[data-test="hospital-data-removal-preview-empty"]', 'There is no data of this hospital stored.');
    }

    public function testRunningRemovalLinksItsProgressAndOnlyItsStarterAndAdministratorsFollowIt(): void
    {
        $admin = $this->admin();
        $runId = $this->pendingRun($admin);

        PasswordLogin::loginUser($this->client, $admin);
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertSelectorTextContains('[data-test="hospital-data-removal-pending"]', 'is being removed');
        self::assertSelectorExists('[data-test="hospital-data-removal-pending"] a[href="/hospitals/data-removal/'.$runId.'"]');
        self::assertSelectorNotExists('form[name="hospital_data_removal"]');

        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId);
        self::assertSelectorTextContains('[data-test="hospital-data-removal-status"]', 'Queued');
        self::assertSelectorExists('[data-controller="hospital-data-removal-progress"][data-hospital-data-removal-progress-url-value="/hospitals/data-removal/'.$runId.'/progress"]');
        self::assertSelectorExists('[data-test="hospital-data-removal-progress"][data-removal-final="false"]');

        PasswordLogin::loginUser($this->client, $this->owner);
        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId.'/progress');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAFailedStepOfARunningRemovalSaysItIsTriedAgain(): void
    {
        $admin = $this->admin();
        $runId = $this->pendingRun($admin);
        $this->connection()->executeStatement(
            'UPDATE hospital_data_removal_run SET status = ?, steps = ? WHERE id = ?',
            ['running', json_encode(['allocation' => ['status' => 'failed'], 'kpi' => ['status' => 'pending']], \JSON_THROW_ON_ERROR), $runId],
        );
        $this->entityManager()->clear();

        $this->client->loginUser($admin);
        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId);

        self::assertSelectorTextContains('[data-test="hospital-data-removal-status"]', 'Running');
        self::assertSelectorTextSame('[data-test="hospital-data-removal-hint"]', 'A step failed and is tried again automatically.');
        self::assertSelectorExists('[data-step-key="allocation"][data-step-status="failed"]');
    }

    public function testASubmitFromAnOlderPageIsRefusedWhileARemovalRuns(): void
    {
        $admin = $this->admin();
        PasswordLogin::loginUser($this->client, $admin);
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="hospital_data_removal"]')->form();
        $form['hospital_data_removal[confirmName]'] = (string) $this->hospital->getName();
        $form['hospital_data_removal[currentPassword]'] = 'password';
        $runId = $this->pendingRun($this->owner);

        $this->client->submit($form);

        self::assertResponseRedirects($this->url());
        self::assertSame([$runId], array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM hospital_data_removal_run')));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.messages', "A removal of this hospital's data is already running.");
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(array $values): void
    {
        $form = $this->client->getCrawler()->filter('form[name="hospital_data_removal"]')->form();
        $this->client->submit($form, array_combine(
            array_map(static fn (string $field): string => 'hospital_data_removal['.$field.']', array_keys($values)),
            $values,
        ));
    }

    private function assertNothingQueued(): void
    {
        self::assertNull($this->connection()->fetchOne('SELECT data_removal_requested_at FROM hospital WHERE id = ?', [$this->hospital->getId()]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM hospital_data_removal_run'));
    }

    /** TOTP with the secret SECRET and the backup code ABCDEFGHJK. */
    private function enableTwoFactor(User $user): void
    {
        $entityManager = $this->entityManager();
        $stored = $entityManager->find(User::class, (int) $user->getId());
        self::assertInstanceOf(User::class, $stored);
        $stored->enableTotpAuthentication(
            self::getContainer()->get(TwoFactorSecretCipher::class)->encrypt(self::SECRET),
            self::SECRET,
            // Lowest bcrypt cost: the default cost makes every hash and every check take about 0.25 s.
            [password_hash('ABCDEFGHJK', \PASSWORD_BCRYPT, ['cost' => 4])],
            new \DateTimeImmutable('2026-11-22 12:00:00'),
        );
        $entityManager->flush();
    }

    /** A run that was requested, but whose background job has not started. */
    private function pendingRun(User $requestedBy): int
    {
        $entityManager = $this->entityManager();
        $hospital = $entityManager->find(Hospital::class, (int) $this->hospital->getId());
        $user = $entityManager->find(User::class, (int) $requestedBy->getId());
        self::assertInstanceOf(Hospital::class, $hospital);
        $now = new \DateTimeImmutable('2026-12-10 10:00');
        $hospital->requestDataRemoval($now);
        $run = new HospitalDataRemovalRun($hospital, $user, ['allocation', 'kpi'], $now);
        $entityManager->persist($run);
        $entityManager->flush();

        return (int) $run->getId();
    }

    private function url(): string
    {
        return '/hospitals/'.$this->hospital->getId().'/edit/data-removal';
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
