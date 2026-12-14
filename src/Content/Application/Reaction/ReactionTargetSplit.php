<?php

declare(strict_types=1);

namespace App\Content\Application\Reaction;

/** Requested reaction targets split by visibility (#1844): bars for the visible ones, placeholders of the others go. */
final readonly class ReactionTargetSplit
{
    /**
     * @param list<ReactionTarget> $visible
     * @param list<ReactionTarget> $hidden
     */
    public function __construct(
        public array $visible,
        public array $hidden,
    ) {
    }
}
