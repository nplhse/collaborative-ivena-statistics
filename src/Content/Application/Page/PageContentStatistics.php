<?php

declare(strict_types=1);

namespace App\Content\Application\Page;

use App\Content\Domain\Enum\PageContentBlockType;

final class PageContentStatistics
{
    /**
     * Ids of the saved explorer views in the enabled statistics blocks.
     *
     * @param list<array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool}> $content
     *
     * @return list<int>
     */
    public static function viewIds(array $content): array
    {
        $viewIds = [];
        foreach ($content as $block) {
            $viewId = $block['data']['viewId'] ?? null;
            if (PageContentBlockType::Statistic->value === $block['type'] && ($block['enabled'] ?? true) && is_int($viewId)) {
                $viewIds[] = $viewId;
            }
        }

        return $viewIds;
    }
}
