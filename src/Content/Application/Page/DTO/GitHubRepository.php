<?php

declare(strict_types=1);

namespace App\Content\Application\Page\DTO;

/**
 * What the plugins block takes over from a public GitHub repository at the time of the request.
 */
final readonly class GitHubRepository
{
    /**
     * @param list<string> $topics
     * @param string|null  $package Composer package of the repository, only when it is published on Packagist
     */
    public function __construct(
        public string $name,
        public ?string $description,
        public ?string $package,
        public array $topics,
        public ?string $license,
        public ?string $release,
        public ?\DateTimeImmutable $releasedAt,
        public \DateTimeImmutable $fetchedAt,
    ) {
    }
}
