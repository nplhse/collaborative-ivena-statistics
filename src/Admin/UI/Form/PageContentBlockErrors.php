<?php

declare(strict_types=1);

namespace App\Admin\UI\Form;

use App\Content\Application\Page\PageContentBlockDataNormalizer;
use App\Content\Application\Page\PageContentMediaResolver;
use App\Content\Application\Page\PageContentValidator;
use App\Content\Domain\Enum\PageContentBlockType;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * Validation messages of one block in the page editor, so the editor can show them at the affected block.
 *
 * The block is prepared as it would be saved (normalized, media resolved) and checked by the content validator. On
 * top of that, icons are checked against the icon set: an unknown icon would only fail when the page is shown.
 */
final readonly class PageContentBlockErrors
{
    public function __construct(
        private PageContentBlockDataNormalizer $normalizer,
        private PageContentMediaResolver $mediaResolver,
        private PageContentValidator $validator,
        private IconRendererInterface $iconRenderer,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param int $position visible position of the block, starting at 1
     *
     * @return list<string>
     */
    public function at(int $position, mixed $block): array
    {
        if (!is_array($block)) {
            return $this->validator->validateBlockAt($position, $block);
        }

        try {
            $prepared = $this->mediaResolver->resolve($this->normalizer->normalize([$block]));
        } catch (\InvalidArgumentException $exception) {
            return [sprintf('Block %d: %s', $position, $exception->getMessage())];
        }

        return [
            ...$this->validator->validateBlockAt($position, $prepared[0] ?? $block),
            ...$this->unknownIcons($position, $prepared[0] ?? $block),
        ];
    }

    /**
     * Icons of cards (#1578), features (#433) and plugins, and the custom highlight icon (#1589), that the icon set does not know.
     *
     * @param array<array-key, mixed> $block
     *
     * @return list<string>
     */
    private function unknownIcons(int $position, array $block): array
    {
        $type = $block['type'] ?? null;
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        if (PageContentBlockType::Highlight->value === $type) {
            $icon = 'custom' === ($data['iconMode'] ?? null) ? trim((string) ($data['icon'] ?? '')) : '';

            return '' !== $icon && !$this->iconExists($icon)
                ? [sprintf('Block %d: %s', $position, $this->unknownIconMessage($icon))]
                : [];
        }

        $items = $data['items'] ?? null;
        $itemName = match ($type) {
            PageContentBlockType::Cards->value => 'card',
            PageContentBlockType::Features->value => 'item',
            PageContentBlockType::Plugins->value => 'plugin',
            default => null,
        };
        if (null === $itemName || !is_array($items)) {
            return [];
        }

        $errors = [];
        foreach (array_values($items) as $index => $item) {
            $icon = is_array($item) ? trim((string) ($item['icon'] ?? '')) : '';
            if ('' !== $icon && !$this->iconExists($icon)) {
                $errors[] = sprintf('Block %d %s %d: %s', $position, $itemName, $index + 1, $this->unknownIconMessage($icon));
            }
        }

        return $errors;
    }

    private function iconExists(string $icon): bool
    {
        try {
            $this->iconRenderer->renderIcon($icon);
        } catch (IconNotFoundException) {
            return false;
        }

        return true;
    }

    private function unknownIconMessage(string $icon): string
    {
        return $this->translator->trans('page.validation.cards_unknown_icon', ['{icon}' => $icon], 'validators');
    }
}
