<?php

declare(strict_types=1);

namespace App\Content\Application\Page;

use App\Content\Domain\Enum\PageContentBlockType;

/**
 * Splits the blocks of the homepage (#433) into horizontal bands: a full-width block is a band of its own, other
 * neighbours with the same background share one. Disabled blocks are left out. The blocks keep their index in the
 * content.
 *
 * @phpstan-type ContentBlock array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool}
 */
final class PageContentBands
{
    /**
     * @param list<ContentBlock> $content
     *
     * @return list<array{fullWidth: bool, shaded: bool, blocks: array<int, ContentBlock>}>
     */
    public static function build(array $content): array
    {
        $bands = [];
        $open = null;
        foreach ($content as $index => $block) {
            if (false === ($block['enabled'] ?? true)) {
                continue;
            }

            $band = [
                'fullWidth' => PageContentBlockType::tryFrom($block['type'])?->isFullWidth() ?? false,
                'shaded' => $block['shaded'] ?? false,
                'blocks' => [$index => $block],
            ];

            if (null !== $open && !$open['fullWidth'] && !$band['fullWidth'] && $open['shaded'] === $band['shaded']) {
                $open['blocks'][$index] = $block;
                continue;
            }

            if (null !== $open) {
                $bands[] = $open;
            }

            $open = $band;
        }

        return null === $open ? $bands : [...$bands, $open];
    }
}
