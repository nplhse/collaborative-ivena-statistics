<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Infrastructure\Http;

use App\Content\Application\Page\GitHubRepositoryException;
use App\Content\Application\Page\GitHubRepositoryFailure;
use App\Content\Infrastructure\Http\GitHubRepositoryClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GitHubRepositoryClientTest extends TestCase
{
    private const string API = 'https://api.github.com/repos/nplhse/cois-ed-visit';
    private const array REPOSITORY = [
        'name' => 'cois-ed-visit',
        'private' => false,
        'description' => 'Visits of the emergency department',
        'topics' => ['ivena', 'symfony-bundle'],
        'license' => ['spdx_id' => 'MIT'],
    ];

    /** @var list<string> */
    private array $requested = [];

    public function testReadsAPublishedPluginWithItsNewestPreRelease(): void
    {
        $repository = $this->client([
            self::API => new JsonMockResponse(self::REPOSITORY),
            self::API.'/releases?per_page=10' => new JsonMockResponse([
                ['tag_name' => 'v0.3.0', 'draft' => true, 'published_at' => null],
                ['tag_name' => 'v0.2.0-beta', 'draft' => false, 'prerelease' => true, 'published_at' => '2026-12-31T19:24:50Z'],
                ['tag_name' => 'v0.1.0', 'draft' => false, 'published_at' => '2026-12-01T10:00:00Z'],
            ]),
            self::API.'/contents/composer.json' => new JsonMockResponse(['name' => 'nplhse/cois-ed-visit']),
            'https://repo.packagist.org/p2/nplhse/cois-ed-visit.json' => new JsonMockResponse(['packages' => []]),
        ])->fetch('https://github.com/nplhse/cois-ed-visit');

        self::assertSame('cois-ed-visit', $repository->name);
        self::assertSame('Visits of the emergency department', $repository->description);
        self::assertSame('nplhse/cois-ed-visit', $repository->package);
        self::assertSame(['ivena', 'symfony-bundle'], $repository->topics);
        self::assertSame('MIT', $repository->license);
        self::assertSame('v0.2.0-beta', $repository->release);
        self::assertSame('2026-12-31', $repository->releasedAt?->format('Y-m-d'));
        self::assertSame('2027-01-02', $repository->fetchedAt->format('Y-m-d'));
    }

    public function testLeavesOutWhatIsMissing(): void
    {
        $repository = $this->client([
            self::API => new JsonMockResponse([...self::REPOSITORY, 'description' => null, 'topics' => [], 'license' => ['spdx_id' => 'NOASSERTION']]),
            self::API.'/releases?per_page=10' => new JsonMockResponse([]),
            self::API.'/contents/composer.json' => new JsonMockResponse(['name' => 'nplhse/cois-ed-visit']),
        ])->fetch('https://github.com/nplhse/cois-ed-visit.git');

        self::assertNull($repository->description);
        self::assertNull($repository->package, 'not on Packagist');
        self::assertSame([], $repository->topics);
        self::assertNull($repository->license);
        self::assertNull($repository->release);
        self::assertNull($repository->releasedAt);
    }

    #[DataProvider('otherAddresses')]
    public function testSendsNoRequestForAnotherAddress(string $address): void
    {
        $this->assertFailure(GitHubRepositoryFailure::InvalidAddress, [], $address);
        self::assertSame([], $this->requested);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherAddresses(): iterable
    {
        yield 'empty' => [''];
        yield 'another host' => ['https://gitlab.com/nplhse/cois-ed-visit'];
        yield 'host that only starts like GitHub' => ['https://github.com.example.org/nplhse/cois-ed-visit'];
        yield 'owner without repository' => ['https://github.com/nplhse'];
        yield 'page inside the repository' => ['https://github.com/nplhse/cois-ed-visit/issues'];
        yield 'parent path' => ['https://github.com/nplhse/..'];
    }

    /**
     * @param array<string, MockResponse> $responses
     */
    #[DataProvider('failures')]
    public function testReportsAFailure(array $responses, GitHubRepositoryFailure $failure): void
    {
        $this->assertFailure($failure, $responses);
    }

    /**
     * @return iterable<string, array{array<string, MockResponse>, GitHubRepositoryFailure}>
     */
    public static function failures(): iterable
    {
        yield 'unknown repository' => [[], GitHubRepositoryFailure::NotFound];
        yield 'private repository, readable with a token' => [[self::API => new JsonMockResponse([...self::REPOSITORY, 'private' => true])], GitHubRepositoryFailure::NotFound];
        yield 'rate limit' => [[self::API => new MockResponse('', ['http_code' => 403])], GitHubRepositoryFailure::RateLimited];
        yield 'server error' => [[self::API => new MockResponse('', ['http_code' => 502])], GitHubRepositoryFailure::Unavailable];
        yield 'no JSON' => [[self::API => new MockResponse('<html>')], GitHubRepositoryFailure::Unavailable];
        yield 'releases fail: they would otherwise look like none' => [
            [self::API => new JsonMockResponse(self::REPOSITORY), self::API.'/releases?per_page=10' => new MockResponse('', ['http_code' => 500])],
            GitHubRepositoryFailure::Unavailable,
        ];
        yield 'offline' => [[self::API => new MockResponse((static function (): \Generator {
            yield new TransportException('offline');
        })())], GitHubRepositoryFailure::Unavailable];
    }

    /**
     * @param array<string, MockResponse> $responses
     */
    private function assertFailure(GitHubRepositoryFailure $failure, array $responses, string $address = 'https://github.com/nplhse/cois-ed-visit'): void
    {
        try {
            $this->client($responses)->fetch($address);
        } catch (GitHubRepositoryException $exception) {
            self::assertSame($failure, $exception->failure);

            return;
        }

        self::fail('No failure reported.');
    }

    /**
     * @param array<string, MockResponse> $responses any other address answers 404
     */
    private function client(array $responses): GitHubRepositoryClient
    {
        $http = new MockHttpClient(function (string $method, string $url) use ($responses): MockResponse {
            $this->requested[] = $url;

            return $responses[$url] ?? new MockResponse('', ['http_code' => 404]);
        });

        return new GitHubRepositoryClient($http, new MockClock('2027-01-02 12:00:00'));
    }
}
