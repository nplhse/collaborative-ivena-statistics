<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Notification;

use App\Content\Domain\Enum\ReactionTargetType;
use App\Content\Domain\Enum\ReactionType;

/**
 * The parameters of a grouped reaction entry (#973), as the message `content.reaction_received.message` reads them.
 * `actorIds` lets account deletion find and remove the names an entry holds.
 */
final class ReactionNotificationParameters
{
    /** How many people an entry names; the rest are counted as others. */
    public const int NAMED_ACTORS = 2;

    /**
     * @param array<string, int>                 $byType reactions per {@see ReactionType} value
     * @param list<array{id: int, name: string}> $actors the latest people of the group, newest first
     *
     * @return array<string, scalar|null>
     */
    public static function of(ReactionTargetType $targetType, ?string $title, int $count, array $byType, array $actors): array
    {
        $breakdown = [];
        foreach (ReactionType::cases() as $type) {
            if (isset($byType[$type->value])) {
                $breakdown[] = $type->emoji().' '.$byType[$type->value];
            }
        }

        return [
            'targetType' => $targetType->value,
            'title' => $title ?? '',
            'count' => $count,
            'breakdown' => implode(' ', $breakdown),
            'actors' => match (true) {
                1 === $count => 'one',
                2 === $count => 'two',
                default => 'many',
            },
            'firstActor' => $actors[0]['name'] ?? null,
            'secondActor' => $actors[1]['name'] ?? null,
            'others' => max(0, $count - self::NAMED_ACTORS),
            'actorIds' => ','.implode(',', array_column($actors, 'id')).',',
        ];
    }
}
