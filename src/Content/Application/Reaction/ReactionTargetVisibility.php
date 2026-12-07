<?php

declare(strict_types=1);

namespace App\Content\Application\Reaction;

use App\Content\Domain\Enum\ReactionTargetType;
use App\User\Domain\Entity\User;

/**
 * Which of the requested reaction targets a viewer may see (#467, #1844). Each provider is asked once for the ids of
 * its type; targets of a type without provider count as hidden. Both lists keep the requested order.
 */
final readonly class ReactionTargetVisibility
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private ReactionTargetRegistry $targets,
    ) {
    }

    /**
     * @param list<ReactionTarget> $requested
     */
    public function split(array $requested, ?User $viewer): ReactionTargetSplit
    {
        $idsByType = [];
        foreach ($requested as $target) {
            $idsByType[$target->type->value][] = $target->id;
        }

        $visibleKeys = [];
        foreach ($idsByType as $type => $ids) {
            $provider = $this->targets->get(ReactionTargetType::from($type));
            foreach ($provider?->visibleIds($ids, $viewer) ?? [] as $id) {
                $visibleKeys[$type.':'.$id] = true;
            }
        }

        $visible = [];
        $hidden = [];
        foreach ($requested as $target) {
            if (isset($visibleKeys[$target->key()])) {
                $visible[] = $target;
            } else {
                $hidden[] = $target;
            }
        }

        return new ReactionTargetSplit($visible, $hidden);
    }
}
