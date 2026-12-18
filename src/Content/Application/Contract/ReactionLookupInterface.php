<?php

declare(strict_types=1);

namespace App\Content\Application\Contract;

use App\Content\Application\Reaction\ReactionTarget;
use App\Content\Domain\Entity\Reaction;
use App\User\Domain\Entity\User;

/**
 * Finds a user's reaction to one target, so it can be replaced or removed (#467, ADR 009).
 */
interface ReactionLookupInterface
{
    public function findByUserAndTarget(User $user, ReactionTarget $target): ?Reaction;
}
