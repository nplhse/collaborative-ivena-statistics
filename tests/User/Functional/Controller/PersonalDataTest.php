<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Controller;

use App\Tests\Support\Security\PasswordLogin;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * "Your data" in the settings (#1576): the page by category with purpose and what the removal does, and the JSON
 * download. The values themselves are covered by `PersonalDataOverviewQueryTest`.
 */
#[ResetDatabase]
final class PersonalDataTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
    }

    public function testTheSettingsOverviewLinksToThePage(): void
    {
        PasswordLogin::loginUser($this->client, $this->alice());

        $this->client->request(Request::METHOD_GET, '/settings');

        self::assertSelectorExists('a[data-testid="settings-tile-personal_data"][href="/settings/personal-data"]');
    }

    public function testThePageShowsEveryCategoryWithItsTreatment(): void
    {
        PasswordLogin::loginUser($this->client, $this->alice());

        $this->client->request(Request::METHOD_GET, '/settings/personal-data');

        self::assertResponseIsSuccessful();
        foreach (['account', 'sign_in', 'access', 'consents', 'settings', 'contributions', 'decisions', 'audit'] as $category) {
            self::assertSelectorExists('[data-testid="personal-data-'.$category.'"] [data-testid="personal-data-treatment"]');
        }
        self::assertSelectorTextContains('[data-testid="personal-data-value-email"]', 'alice@example.test');
        self::assertSelectorTextContains('[data-testid="personal-data-account"] [data-testid="personal-data-treatment"]', 'Replaced by a placeholder');
        self::assertSelectorTextContains('[data-testid="personal-data-contributions"] [data-testid="personal-data-treatment"]', 'Kept without your name');
        self::assertSelectorTextContains('[data-testid="personal-data-value-roles"]', 'Participant');
        self::assertStringNotContainsString($this->passwordHash(), (string) $this->client->getResponse()->getContent());
        self::assertSelectorNotExists('[data-testid="personal-data-plugin-removed"]');
    }

    public function testARemovedPluginWithDataIsNamedAsNotIncluded(): void
    {
        PasswordLogin::loginUser($this->client, $this->alice());
        self::getContainer()->get(Connection::class)->insert('doctrine_migration_versions', ['version' => 'Cois\\Plugin\\Gone\\Migrations\\Version20261201000000', 'executed_at' => '2026-12-01 10:00:00', 'execution_time' => 1]);

        $this->client->request(Request::METHOD_GET, '/settings/personal-data');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="personal-data-plugin-removed"]', 'Cois\\Plugin\\Gone\\Migrations');
    }

    public function testTheDownloadIsJsonWithoutSecrets(): void
    {
        PasswordLogin::loginUser($this->client, $this->alice());

        $this->client->request(Request::METHOD_GET, '/settings/personal-data/download');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertStringStartsWith('attachment; filename=personal-data-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $content = (string) $this->client->getResponse()->getContent();
        /** @var array{generated_at: string, categories: list<array{category: string, on_account_removal: string, values: array<string, mixed>, records: array<string, int>}>} $data */
        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('account', $data['categories'][0]['category']);
        self::assertSame('replaced', $data['categories'][0]['on_account_removal']);
        self::assertSame('alice@example.test', $data['categories'][0]['values']['email']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', (string) $data['categories'][0]['values']['registered_at']);
        self::assertArrayNotHasKey('own_texts', $data, 'the texts are a download of their own');
        self::assertStringNotContainsString($this->passwordHash(), $content);
    }

    public function testTheTextsAreTheirOwnDownload(): void
    {
        $alice = $this->alice();
        self::getContainer()->get(Connection::class)->insert('feedback', ['category' => 'other', 'message' => 'My feedback.', 'status' => 'new', 'created_at' => '2026-11-05 10:00:00', 'submitted_by_id' => $alice->getId(), 'page_url' => '/', 'classification' => 'pending']);
        PasswordLogin::loginUser($this->client, $alice);

        $this->client->request(Request::METHOD_GET, '/settings/personal-data/texts');

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('attachment; filename=personal-data-texts-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        /** @var array{generated_at: string, blog_comments: list<mixed>, data_request_comments: list<mixed>, feedback: list<array{written_at: string, text: string}>, hospital_assignment_requests: list<mixed>} $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['generated_at', 'blog_comments', 'data_request_comments', 'feedback', 'hospital_assignment_requests'], array_keys($data));
        self::assertSame('My feedback.', $data['feedback'][0]['text']);
        self::assertStringStartsWith('2026-11-05T10:00:00', $data['feedback'][0]['written_at']);
    }

    public function testAnonymousVisitorsAreSentToTheSignIn(): void
    {
        $this->client->request(Request::METHOD_GET, '/settings/personal-data/download');

        self::assertResponseRedirects('/login');
    }

    private function alice(): User
    {
        return UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function passwordHash(): string
    {
        return (string) self::getContainer()->get(Connection::class)->fetchOne("SELECT password FROM \"user\" WHERE username = 'alice'");
    }
}
