<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Key change page (ADR 027, #1050): hospital owner or administrator only, confirmation by the hospital
 * name. The flow itself is covered by EncounterKeyChangeTest.
 */
#[ResetDatabase]
final class EncounterKeyChangeControllerTest extends WebTestCase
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
    }

    public function testPageExplainsTheOptionsAndAsksForTheHospitalName(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="encounter-key-change-purpose"]', 'without learning who the patient is');
        self::assertSelectorTextContains('[data-test="encounter-key-change-when"]', 'lost');
        self::assertSelectorTextContains('[data-test="encounter-key-change-option-keep"]', 'counted twice');
        self::assertSelectorTextContains('[data-test="encounter-key-change-option-delete"]', 'There are no encounters yet.');
        self::assertSelectorExists('[data-test="encounter-key-change-safety"] input[name="encounter_key_change[confirmName]"]');
        self::assertSelectorExists('[data-test="encounter-key-change-safety"] button[data-bs-target="#encounter-key-change-modal"][data-encounter-key-change-target="submit"]');
        self::assertSelectorExists('[data-test="encounter-key-change-modal"] button[type="submit"][form="encounter-key-change-form"]');
        $controller = $crawler->filter('[data-controller="encounter-key-change"]');
        self::assertSame((string) $this->hospital->getName(), $controller->attr('data-encounter-key-change-hospital-name-value'));
        self::assertStringContainsString('only upload new periods', (string) $controller->attr('data-encounter-key-change-keep-message-value'));
        self::assertSelectorExists('a[href="'.$this->url().'"]');
    }

    /**
     * @return iterable<string, array{'owner'|'administrator', string, string}>
     */
    public static function keyChanges(): iterable
    {
        yield 'owner keeps the encounters' => ['owner', 'keep', 'Your existing encounters have been kept.'];
        yield 'administrator deletes the encounters' => ['administrator', 'delete', 'Your existing encounters are being deleted.'];
    }

    /**
     * @param 'owner'|'administrator' $user
     */
    #[DataProvider('keyChanges')]
    public function testTheKeyIsChangedAfterTypingTheHospitalName(string $user, string $option, string $message): void
    {
        $users = ['owner' => $this->owner, 'administrator' => $this->admin()];
        PasswordLogin::loginUser($this->client, $users[$user]);
        $form = $this->client->request(Request::METHOD_GET, $this->url())->filter('form[name="encounter_key_change"]')->form();
        $form['encounter_key_change[option]'] = $option;
        $form['encounter_key_change[confirmName]'] = (string) $this->hospital->getName();

        $this->client->submit($form);

        self::assertResponseRedirects($this->url());
        self::assertSame(['key_generation' => 2, 'key_change_in_progress' => false], $this->keyState());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'The key has been changed. '.$message);
    }

    public function testHospitalNameInTheHintIsEmphasisedAndEscaped(): void
    {
        $hospital = $this->entityManager()->find(Hospital::class, (int) $this->hospital->getId());
        self::assertInstanceOf(Hospital::class, $hospital);
        $hospital->setName('Klinik <A & B>');
        $this->entityManager()->flush();

        PasswordLogin::loginUser($this->client, $this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, $this->url());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            '<strong><em>Klinik &lt;A &amp; B&gt;</em></strong>',
            $crawler->filter('#encounter_key_change_confirmName_help')->html(),
        );
    }

    public function testWrongHospitalNameChangesNothing(): void
    {
        PasswordLogin::loginUser($this->client, $this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, $this->url());

        $form = $crawler->filter('form[name="encounter_key_change"]')->form();
        $form['encounter_key_change[option]'] = 'delete';
        $form['encounter_key_change[confirmName]'] = 'Another hospital';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[name="encounter_key_change"]', 'The name does not match this hospital.');
        self::assertNull($this->keyState());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function keyChangeRequests(): iterable
    {
        yield 'page' => [Request::METHOD_GET, []];
        yield 'form' => [Request::METHOD_POST, ['encounter_key_change' => ['option' => 'delete']]];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('keyChangeRequests')]
    public function testUserWithEveryEncounterGrantCannotChangeTheKey(string $method, array $parameters): void
    {
        $uploader = $this->user();
        $this->hospitalGrant($this->hospital, $uploader);
        $this->encounterGrant($this->hospital, $uploader, [EncounterGrantAction::Upload, EncounterGrantAction::Review]);
        PasswordLogin::loginUser($this->client, $uploader);

        $this->client->request($method, $this->url(), $parameters);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertNull($this->keyState());
    }

    public function testOwnerWithoutBetaRoleCannotChangeTheKey(): void
    {
        $owner = $this->user(['ROLE_USER', 'ROLE_PARTICIPANT']);
        $hospital = $this->hospital($owner);

        PasswordLogin::loginUser($this->client, $owner);
        $this->client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/encounter-key');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testPageShowsTheChangeInProgressInsteadOfTheForm(): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            "INSERT INTO encounter_key_state (hospital_id, key_generation, key_change_in_progress, created_at) VALUES (?, 2, true, '2026-11-01 10:00:00')",
            [$this->hospital->getId()],
        );

        PasswordLogin::loginUser($this->client, $this->owner);
        $this->client->request(Request::METHOD_GET, $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-test="encounter-key-change-in-progress"]');
        self::assertSelectorNotExists('form[name="encounter_key_change"]');
    }

    private function url(): string
    {
        return '/hospitals/'.$this->hospital->getId().'/edit/encounter-key';
    }

    /**
     * @return array{key_generation: int, key_change_in_progress: bool}|null
     */
    private function keyState(): ?array
    {
        $row = $this->entityManager()->getConnection()->fetchAssociative(
            'SELECT key_generation, key_change_in_progress FROM encounter_key_state WHERE hospital_id = ?',
            [$this->hospital->getId()],
        );

        return false === $row ? null : ['key_generation' => (int) $row['key_generation'], 'key_change_in_progress' => (bool) $row['key_change_in_progress']];
    }
}
