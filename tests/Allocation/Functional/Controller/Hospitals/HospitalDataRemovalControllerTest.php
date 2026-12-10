<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Hospitals;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Pages of the removal of a hospital's data (#1539): the danger zone on the hospital edit pages, for the responsible
 * person and administrators, and the page that follows a run, for the person who started it and administrators.
 * The removal itself is covered by HospitalDataRemovalTest; here the test transport runs it within the request.
 */
#[ResetDatabase]
#[Group('materialized-view')]
final class HospitalDataRemovalControllerTest extends WebTestCase
{
    use EncounterTestFixtures;
    use Factories;

    private KernelBrowser $client;

    private User $owner;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->owner = $this->user();
        $this->hospital = $this->hospital($this->owner);
        // One permission, so the preview has a row: "Allocations and permissions", Permissions 1.
        $this->hospitalGrant($this->hospital, $this->user());
    }

    public function testPageShowsWhatIsRemovedAndAsksForTheHospitalName(): void
    {
        $this->client->loginUser($this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="hospital-data-removal-preview"] [data-step-key="allocation"]', 'Permissions: 1');
        self::assertSelectorTextContains('[data-test="hospital-data-removal-keeps"]', 'marked as not participating');
        self::assertSelectorExists('[data-test="hospital-data-removal-safety"] input[name="hospital_data_removal[confirmName]"]');
        self::assertSelectorExists('[data-test="hospital-data-removal-safety"] button[data-bs-target="#hospital-data-removal-modal"][data-hospital-data-removal-target="submit"]');
        self::assertSelectorExists('[data-test="hospital-data-removal-modal"] button[type="submit"][form="hospital-data-removal-form"]');
        self::assertSame((string) $this->hospital->getName(), $crawler->filter('[data-controller="hospital-data-removal"]')->attr('data-hospital-data-removal-hospital-name-value'));
        self::assertSelectorTextContains('a[href="'.$this->url().'"]', 'Data deletion');
    }

    public function testOnlyTheResponsiblePersonAndAdministratorsMayRemoveTheData(): void
    {
        $this->client->loginUser($this->user());
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->loginUser($this->admin());
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertResponseIsSuccessful();
    }

    public function testWrongHospitalNameChangesNothing(): void
    {
        $this->client->loginUser($this->owner);
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="hospital_data_removal"]')->form();
        $form['hospital_data_removal[confirmName]'] = 'Another hospital';

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="hospital_data_removal"]', 'The name does not match this hospital.');
        self::assertNull($this->connection()->fetchOne('SELECT data_removal_requested_at FROM hospital WHERE id = ?', [$this->hospital->getId()]));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM hospital_data_removal_run'));
    }

    public function testResponsiblePersonRemovesTheDataAndFollowsTheSteps(): void
    {
        $this->client->loginUser($this->owner);
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="hospital_data_removal"]')->form();
        $form['hospital_data_removal[confirmName]'] = (string) $this->hospital->getName();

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

        $this->client->loginUser($this->admin());
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertSelectorTextContains('[data-test="hospital-data-removal-last"]', 'The data of this hospital was removed on');
        self::assertSelectorExists('[data-test="hospital-data-removal-last"] a[href="/hospitals/data-removal/'.$runId.'"]');
        self::assertSelectorTextContains('[data-test="hospital-data-removal-preview-empty"]', 'There is no data of this hospital stored.');
    }

    public function testRunningRemovalLinksItsProgressAndOnlyItsStarterAndAdministratorsFollowIt(): void
    {
        $admin = $this->admin();
        $runId = $this->pendingRun($admin);

        $this->client->loginUser($admin);
        $this->client->request(Request::METHOD_GET, $this->url());
        self::assertSelectorTextContains('[data-test="hospital-data-removal-pending"]', 'is being removed');
        self::assertSelectorExists('[data-test="hospital-data-removal-pending"] a[href="/hospitals/data-removal/'.$runId.'"]');
        self::assertSelectorNotExists('form[name="hospital_data_removal"]');

        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId);
        self::assertSelectorTextContains('[data-test="hospital-data-removal-status"]', 'Queued');
        self::assertSelectorExists('[data-controller="hospital-data-removal-progress"][data-hospital-data-removal-progress-url-value="/hospitals/data-removal/'.$runId.'/progress"]');
        self::assertSelectorExists('[data-test="hospital-data-removal-progress"][data-removal-final="false"]');

        $this->client->loginUser($this->owner);
        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request(Request::METHOD_GET, '/hospitals/data-removal/'.$runId.'/progress');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testASubmitFromAnOlderPageIsRefusedWhileARemovalRuns(): void
    {
        $admin = $this->admin();
        $this->client->loginUser($admin);
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="hospital_data_removal"]')->form();
        $form['hospital_data_removal[confirmName]'] = (string) $this->hospital->getName();
        $runId = $this->pendingRun($this->owner);

        $this->client->submit($form);

        self::assertResponseRedirects($this->url());
        self::assertSame([$runId], array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM hospital_data_removal_run')));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.messages', "A removal of this hospital's data is already running.");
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
