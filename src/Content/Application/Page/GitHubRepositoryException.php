<?php

declare(strict_types=1);

namespace App\Content\Application\Page;

final class GitHubRepositoryException extends \RuntimeException
{
    public function __construct(public readonly GitHubRepositoryFailure $failure, ?\Throwable $previous = null)
    {
        parent::__construct('GitHub repository: '.$failure->value, previous: $previous);
    }
}
