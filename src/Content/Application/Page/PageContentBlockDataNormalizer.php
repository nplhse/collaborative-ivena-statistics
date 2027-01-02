<?php

declare(strict_types=1);

namespace App\Content\Application\Page;

use App\Content\Domain\Enum\PageContentBlockType;
use App\Content\Domain\Enum\PageKeyFigure;

final readonly class PageContentBlockDataNormalizer
{
    /** @var array<string, list<string>> */
    private const array ALLOWED_FIELDS_BY_TYPE = [
        PageContentBlockType::Richtext->value => ['html'],
        PageContentBlockType::Image->value => [
            'mediaId', 'src', 'alt', 'caption', 'size', 'float', 'width', 'height',
        ],
        PageContentBlockType::Cta->value => [
            'headline', 'buttonLabel', 'buttonUrl', 'mediaId', 'linkType', 'openInNewTab',
        ],
        PageContentBlockType::Quote->value => ['text'],
        PageContentBlockType::Headline->value => [
            'text', 'level', 'align', 'spacingBefore', 'spacingAfter',
        ],
        PageContentBlockType::Highlight->value => [
            'variant', 'title', 'html', 'iconMode', 'icon',
        ],
        PageContentBlockType::Accordion->value => ['items'],
        PageContentBlockType::HelpSearch->value => [],
        PageContentBlockType::HelpTopics->value => [],
        PageContentBlockType::Cards->value => ['items'],
        PageContentBlockType::ChildPages->value => ['numbered'],
        PageContentBlockType::ReadMore->value => ['title', 'items'],
        PageContentBlockType::BoardMembers->value => [],
        PageContentBlockType::Hero->value => [
            'title', 'text', 'buttonLabel', 'buttonUrl', 'secondaryButtonLabel', 'secondaryButtonUrl',
        ],
        PageContentBlockType::KeyFigures->value => PageKeyFigure::FIELDS,
        PageContentBlockType::Features->value => ['title', 'text', 'layout', 'mediaPosition', 'items', 'media'],
        PageContentBlockType::Statistic->value => ['title', 'text', 'viewId'],
        PageContentBlockType::Plugins->value => ['items'],
    ];

    /** @var list<string> */
    private const array CARD_ITEM_TEXT_FIELDS = ['icon', 'title', 'html', 'linkUrl', 'linkLabel'];

    /** @var list<string> */
    private const array FEATURE_ITEM_TEXT_FIELDS = ['icon', 'title', 'text', 'linkUrl', 'linkLabel'];

    /** @var list<string> */
    private const array READ_MORE_ITEM_TEXT_FIELDS = ['linkUrl', 'linkLabel'];

    /** @var list<string> */
    private const array PLUGIN_ITEM_TEXT_FIELDS = ['icon', 'title', 'text', 'linkUrl', 'package', 'topics', 'license', 'release', 'releasedAt', 'fetchedAt'];

    /**
     * @param list<mixed> $content
     *
     * @return list<array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool}>
     */
    public function normalize(array $content): array
    {
        $normalized = [];

        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }

            /** @var array<string, mixed> $block */
            $typeValue = $block['type'] ?? null;
            $type = is_string($typeValue) && '' !== trim($typeValue)
                ? $typeValue
                : PageContentBlockType::Richtext->value;

            $dataValue = $block['data'] ?? null;
            $data = is_array($dataValue) ? $dataValue : [];
            $allowed = self::ALLOWED_FIELDS_BY_TYPE[$type] ?? [];

            /** @var array<string, mixed> $filteredData */
            $filteredData = [] === $allowed
                ? []
                : array_intersect_key($data, array_flip($allowed));

            if (PageContentBlockType::Accordion->value === $type) {
                $filteredData['items'] = $this->normalizeAccordionItems($data['items'] ?? []);
            }

            if (PageContentBlockType::Cards->value === $type) {
                $filteredData['items'] = $this->normalizeTextItems($data['items'] ?? [], self::CARD_ITEM_TEXT_FIELDS);
            }

            if (PageContentBlockType::Plugins->value === $type) {
                $filteredData['items'] = $this->normalizePluginItems($data['items'] ?? []);
            }

            if (PageContentBlockType::ReadMore->value === $type) {
                // The heading is optional (#2552): the form sends an empty field as null; without one the block shows
                // its default heading.
                if (!is_string($filteredData['title'] ?? null)) {
                    unset($filteredData['title']);
                }

                $filteredData['items'] = $this->normalizeTextItems($data['items'] ?? [], self::READ_MORE_ITEM_TEXT_FIELDS);
            }

            if (PageContentBlockType::ChildPages->value === $type) {
                $filteredData['numbered'] = (bool) ($data['numbered'] ?? false);
            }

            if (PageContentBlockType::Hero->value === $type || PageContentBlockType::KeyFigures->value === $type) {
                $filteredData = $this->normalizeTextFields($filteredData);
            }

            if (PageContentBlockType::Features->value === $type) {
                $filteredData = [
                    ...$this->normalizeTextFields(array_intersect_key($data, ['title' => true, 'text' => true])),
                    'layout' => 'list' === ($data['layout'] ?? null) ? 'list' : 'grid',
                    'mediaPosition' => 'left' === ($data['mediaPosition'] ?? null) ? 'left' : 'right',
                    'items' => $this->normalizeTextItems($data['items'] ?? [], self::FEATURE_ITEM_TEXT_FIELDS),
                    'media' => $this->normalizeFeatureMedia($data['media'] ?? []),
                ];
            }

            if (PageContentBlockType::Statistic->value === $type) {
                $viewId = filter_var($data['viewId'] ?? null, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $filteredData = [
                    ...$this->normalizeTextFields(array_intersect_key($data, ['title' => true, 'text' => true])),
                    ...(false === $viewId ? [] : ['viewId' => $viewId]),
                ];
            }

            if (PageContentBlockType::Image->value === $type) {
                $filteredData['size'] = $this->normalizeImageSize($data);
                $filteredData['float'] = $this->normalizeImageFloat($data);
            }

            $normalizedBlock = ['type' => $type];

            if (array_key_exists('enabled', $block)) {
                $normalizedBlock['enabled'] = (bool) $block['enabled'];
            }

            // Only the homepage uses it (#433), so it is stored only when set.
            if (true === (bool) ($block['shaded'] ?? false)) {
                $normalizedBlock['shaded'] = true;
            }

            $normalizedBlock['data'] = $filteredData;

            $normalized[] = $normalizedBlock;
        }

        return $normalized;
    }

    /**
     * @return list<array{title?: string, html?: string, openByDefault?: bool}>
     */
    private function normalizeAccordionItems(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        $normalized = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $normalizedItem = [];

            if (array_key_exists('title', $item) && is_string($item['title'])) {
                $normalizedItem['title'] = $item['title'];
            }

            if (array_key_exists('html', $item) && is_string($item['html'])) {
                $normalizedItem['html'] = $item['html'];
            }

            if (array_key_exists('openByDefault', $item)) {
                $normalizedItem['openByDefault'] = (bool) $item['openByDefault'];
            }

            if ([] !== $normalizedItem) {
                $normalized[] = $normalizedItem;
            }
        }

        return $normalized;
    }

    /**
     * Trims the text fields and drops empty ones; the form sends an empty field as null.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private function normalizeTextFields(array $data): array
    {
        $texts = array_map(static fn (mixed $value): string => is_string($value) ? trim($value) : '', $data);

        return array_filter($texts, static fn (string $value): bool => '' !== $value);
    }

    /**
     * Keeps the trimmed text fields of each item and drops items without any text.
     *
     * @param list<string> $fields
     *
     * @return list<array<string, string>>
     */
    private function normalizeTextItems(mixed $items, array $fields): array
    {
        if (!is_array($items)) {
            return [];
        }

        $normalized = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $normalizedItem = [];
            foreach ($fields as $field) {
                if (array_key_exists($field, $item) && is_string($item[$field])) {
                    $normalizedItem[$field] = trim($item[$field]);
                }
            }

            if ([] !== array_filter($normalizedItem, static fn (string $value): bool => '' !== $value)) {
                $normalized[] = $normalizedItem;
            }
        }

        return $normalized;
    }

    /**
     * Only filled fields are stored. The page formats the two dates, so a value that is no date is dropped.
     *
     * @return list<array<string, string>>
     */
    private function normalizePluginItems(mixed $items): array
    {
        return array_map(static function (array $item): array {
            foreach (['releasedAt', 'fetchedAt'] as $field) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $item[$field] ?? '');
                if (false === $date || $date->format('Y-m-d') !== $item[$field]) {
                    unset($item[$field]);
                }
            }

            return array_filter($item, static fn (string $value): bool => '' !== $value);
        }, $this->normalizeTextItems($items, self::PLUGIN_ITEM_TEXT_FIELDS));
    }

    /**
     * Drops images without any input; what the media resolver adds (address, size) stays.
     *
     * @return list<array<string, mixed>>
     */
    private function normalizeFeatureMedia(mixed $media): array
    {
        if (!is_array($media)) {
            return [];
        }

        $normalized = [];

        foreach ($media as $image) {
            if (!is_array($image)) {
                continue;
            }

            $image = array_filter(
                array_intersect_key($image, array_flip(['mediaId', 'src', 'alt', 'caption', 'width', 'height'])),
                static fn (mixed $value): bool => null !== $value && '' !== $value,
            );

            if ([] !== $image) {
                $normalized[] = $image;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function normalizeImageSize(array $data): string
    {
        $size = $data['size'] ?? null;
        if (is_string($size) && in_array($size, ['auto', 'sm', 'md', 'lg'], true)) {
            return $size;
        }

        $preset = (string) ($data['widthPreset'] ?? '');

        return match ($preset) {
            'sm' => 'sm',
            'md' => 'md',
            'lg' => 'lg',
            default => 'auto',
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function normalizeImageFloat(array $data): string
    {
        $float = (string) ($data['float'] ?? 'none');

        return in_array($float, ['none', 'left', 'right'], true) ? $float : 'none';
    }
}
