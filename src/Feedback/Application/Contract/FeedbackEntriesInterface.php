<?php

declare(strict_types=1);

namespace App\Feedback\Application\Contract;

use App\Feedback\Domain\Entity\Feedback;

/**
 * Reads all stored feedback for a re-check with the current spam rules (#964, ADR 009).
 */
interface FeedbackEntriesInterface
{
    /**
     * @return list<Feedback> oldest first
     */
    public function findAllOldestFirst(): array;
}
