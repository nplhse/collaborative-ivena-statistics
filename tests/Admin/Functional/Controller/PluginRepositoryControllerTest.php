<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Values for an entry of the plugins block in the page editor.
 */
#[ResetDatabase]
final class PluginRepositoryControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testAnswersWithTheFieldsOfTheEntry(): void
    {
        self::mockTime('2027-01-02 12:00:00');
        self::getContainer()->set(HttpClientInterface::class, new MockHttpClient(static fn (string $method, string $url): MockResponse => match (true) {
            str_ends_with($url, '/repos/nplhse/plugin') => new JsonMockResponse(['name' => 'plugin', 'topics' => ['ivena', 'mts']]),
            str_contains($url, '/releases') => new JsonMockResponse([['tag_name' => 'v1.0.0', 'published_at' => '2026-12-31T19:24:50Z']]),
            default => new MockResponse('', ['http_code' => 404]),
        }));
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request('GET', '/admin/plugin-repository', ['address' => 'https://github.com/nplhse/plugin']);

        self::assertResponseIsSuccessful();
        self::assertSame([
            'title' => 'plugin',
            'text' => '',
            'package' => '',
            'topics' => 'ivena, mts',
            'license' => '',
            'release' => 'v1.0.0',
            'releasedAt' => '2026-12-31',
            'fetchedAt' => '2027-01-02',
        ], json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testExplainsAnAddressThatIsNotOnGitHub(): void
    {
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request('GET', '/admin/plugin-repository', ['address' => 'https://example.org/plugin']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter the address of a repository on GitHub', (string) $this->client->getResponse()->getContent());
    }

    public function testOnlyAdministratorsMayAsk(): void
    {
        $this->client->loginUser(UserFactory::new()->asBoardMember()->create());

        $this->client->request('GET', '/admin/plugin-repository', ['address' => 'https://github.com/nplhse/plugin']);

        self::assertResponseStatusCodeSame(403);
    }
}
