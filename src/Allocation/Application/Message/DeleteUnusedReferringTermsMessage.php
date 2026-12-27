<?php

declare(strict_types=1);

namespace App\Allocation\Application\Message;

/**
 * Triggers the daily removal of open referring terms that no allocation uses any more (#3279).
 */
final readonly class DeleteUnusedReferringTermsMessage
{
}
