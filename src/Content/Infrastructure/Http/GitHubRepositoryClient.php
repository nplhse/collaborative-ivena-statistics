<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Http;

use App\Content\Application\Page\DTO\GitHubRepository;
use App\Content\Application\Page\GitHubRepositoryException;
use App\Content\Application\Page\GitHubRepositoryFailure;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads a public repository from the GitHub API. It needs no key: GitHub then allows 60 requests per hour and IP, and one
 * call sends three.
 */
final readonly class GitHubRepositoryClient
{
    /** Owner and name as GitHub allows them. Only these two parts of the address reach the request. */
    private const string ADDRESS_PATTERN = '~^https://github\.com/(?<owner>[a-z0-9][a-z0-9-]*)/(?<name>[a-z0-9_.-]+?)(?:\.git)?/?$~iD';
    private const string PACKAGE_PATTERN = '~^[a-z0-9_.-]+/[a-z0-9_.-]+$~D';
    private const int TIMEOUT_SECONDS = 10;

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GitHubRepositoryException
     */
    public function fetch(string $address): GitHubRepository
    {
        if (1 !== preg_match(self::ADDRESS_PATTERN, $address, $match) || \in_array($match['name'], ['.', '..'], true)) {
            throw new GitHubRepositoryException(GitHubRepositoryFailure::InvalidAddress);
        }

        $api = \sprintf('https://api.github.com/repos/%s/%s', $match['owner'], $match['name']);

        try {
            $repository = $this->get($api);
            // A GITHUB_TOKEN of the instance may also read private repositories; they must not reach a public page.
            if (null === $repository || true === ($repository['private'] ?? null)) {
                throw new GitHubRepositoryException(GitHubRepositoryFailure::NotFound);
            }

            $release = $this->newestRelease($this->get($api.'/releases?per_page=10') ?? []);
            $composer = $this->get($api.'/contents/composer.json', 'application/vnd.github.raw+json') ?? [];

            return new GitHubRepository(
                name: $this->text($repository['name'] ?? null) ?? $match['name'],
                description: $this->text($repository['description'] ?? null),
                package: $this->publishedPackage($this->text($composer['name'] ?? null)),
                topics: array_values(array_filter(\is_array($repository['topics'] ?? null) ? $repository['topics'] : [], \is_string(...))),
                license: $this->license($repository['license'] ?? null),
                release: $this->text($release['tag_name'] ?? null),
                releasedAt: $this->date($release['published_at'] ?? null),
                fetchedAt: $this->clock->now(),
            );
        } catch (TransportExceptionInterface|DecodingExceptionInterface $exception) {
            throw new GitHubRepositoryException(GitHubRepositoryFailure::Unavailable, $exception);
        }
    }

    /**
     * @return array<array-key, mixed>|null null when the address does not exist
     */
    private function get(string $url, string $accept = 'application/vnd.github+json'): ?array
    {
        $response = $this->httpClient->request('GET', $url, [
            'headers' => ['Accept' => $accept],
            'timeout' => self::TIMEOUT_SECONDS,
            'max_duration' => self::TIMEOUT_SECONDS,
        ]);

        return match ($response->getStatusCode()) {
            Response::HTTP_OK => $response->toArray(false),
            Response::HTTP_NOT_FOUND => null,
            Response::HTTP_FORBIDDEN, Response::HTTP_TOO_MANY_REQUESTS => throw new GitHubRepositoryException(GitHubRepositoryFailure::RateLimited),
            default => throw new GitHubRepositoryException(GitHubRepositoryFailure::Unavailable),
        };
    }

    /**
     * Pre-releases count: "releases/latest" leaves them out, and a plugin in beta has nothing else.
     *
     * @param array<array-key, mixed> $releases newest first
     *
     * @return array<array-key, mixed>
     */
    private function newestRelease(array $releases): array
    {
        foreach ($releases as $release) {
            if (\is_array($release) && true !== ($release['draft'] ?? null)) {
                return $release;
            }
        }

        return [];
    }

    /** Without a package on Packagist, "composer require" would fail for the readers of the page. */
    private function publishedPackage(?string $package): ?string
    {
        if (null === $package || 1 !== preg_match(self::PACKAGE_PATTERN, $package)) {
            return null;
        }

        return null === $this->get(\sprintf('https://repo.packagist.org/p2/%s.json', $package), 'application/json') ? null : $package;
    }

    private function license(mixed $license): ?string
    {
        $id = \is_array($license) ? $this->text($license['spdx_id'] ?? null) : null;

        return 'NOASSERTION' === $id ? null : $id;
    }

    private function text(mixed $value): ?string
    {
        return \is_string($value) && '' !== trim($value) ? trim($value) : null;
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        return \is_string($value) && false !== ($date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value)) ? $date : null;
    }
}
