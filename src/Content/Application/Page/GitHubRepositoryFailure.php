<?php

declare(strict_types=1);

namespace App\Content\Application\Page;

enum GitHubRepositoryFailure: string
{
    case InvalidAddress = 'invalid_address';
    case NotFound = 'not_found';
    case RateLimited = 'rate_limited';
    case Unavailable = 'unavailable';

    public function translationKey(): string
    {
        return 'page.editor.repository.'.$this->value;
    }
}
