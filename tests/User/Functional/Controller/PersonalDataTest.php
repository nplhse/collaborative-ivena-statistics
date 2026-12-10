<?php

declare(strict_types=1);

namespace App\Tests\User\Functional\Controller;

use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Your data" in the settings (#1576): the page by category with purpose and what the removal does, and the JSON
 * download. The values themselves are covered by `PersonalDataOverviewQueryTest`.
 */
#[ResetDatabase]
final class PersonalDataTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
    }

    public function testTheSettingsOverviewLinksToThePage(): void
    {
        $this->client->loginUser($this->alice());

        $this->client->request(Request::METHOD_GET, '/settings');

        self::assertSelectorExists('a[data-testid="settings-tile-personal_data"][href="/settings/personal-data"]');
    }

    public function testThePageShowsEveryCategoryWithItsTreatment(): void
    {
        $this->client->loginUser($this->alice());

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
    }

    public function testTheDownloadIsJsonWithoutSecrets(): void
    {
        $this->client->loginUser($this->alice());

        $this->client->request(Request::METHOD_GET, '/settings/personal-data/download');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertStringStartsWith('attachment; filename=personal-data-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $content = (string) $this->client->getResponse()->getContent();
        /** @var array{generated_at: string, categories: list<array{category: string, on_account_removal: string, values: array<string, mixed>, records: array<string, int>}>, own_texts: array<string, list<array<string, mixed>>>} $data */
        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('account', $data['categories'][0]['category']);
        self::assertSame('replaced', $data['categories'][0]['on_account_removal']);
        self::assertSame('alice@example.test', $data['categories'][0]['values']['email']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', (string) $data['categories'][0]['values']['registered_at']);
        self::assertSame(['blog_comments', 'data_request_comments', 'feedback', 'hospital_assignment_requests'], array_keys($data['own_texts']));
        self::assertStringNotContainsString($this->passwordHash(), $content);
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
