<?php

declare(strict_types=1);

namespace App\Content\Application\Page;

use App\Content\Application\Media\MediaFigureAttachmentUnwrapper;
use App\Content\Domain\Enum\PageContentBlockType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

final readonly class PageContentSanitizer
{
    public function __construct(
        #[Autowire(service: 'html_sanitizer.sanitizer.page_richtext')]
        private HtmlSanitizerInterface $pageRichtextSanitizer,
        private MediaFigureAttachmentUnwrapper $mediaFigureAttachmentUnwrapper,
    ) {
    }

    /**
     * @param list<array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool}> $content
     *
     * @return list<array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool}>
     */
    public function sanitize(array $content): array
    {
        $sanitized = [];

        foreach ($content as $block) {
            $type = $block['type'] ?? null;

            if (PageContentBlockType::Richtext->value === $type) {
                $sanitized[] = $this->sanitizeHtmlField($block, 'html');
                continue;
            }

            if (PageContentBlockType::Highlight->value === $type) {
                $sanitized[] = $this->sanitizeHtmlField($block, 'html');
                continue;
            }

            if (PageContentBlockType::Accordion->value === $type || PageContentBlockType::Cards->value === $type) {
                $sanitized[] = $this->sanitizeItemsBlock($block);
                continue;
            }

            $sanitized[] = $block;
        }

        return $sanitized;
    }

    /**
     * @param array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool} $block
     *
     * @return array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool}
     */
    private function sanitizeHtmlField(array $block, string $field): array
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $html = (string) ($data[$field] ?? '');
        $data[$field] = $this->sanitizeHtml($html);
        $block['data'] = $data;

        return $block;
    }

    /**
     * @param array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool} $block
     *
     * @return array{type: string, data: array<string, mixed>, enabled?: bool, shaded?: bool}
     */
    private function sanitizeItemsBlock(array $block): array
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $sanitizedItems = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $html = (string) ($item['html'] ?? '');
            $item['html'] = $this->sanitizeHtml($html);
            $sanitizedItems[] = $item;
        }

        $data['items'] = $sanitizedItems;
        $block['data'] = $data;

        return $block;
    }

    private function sanitizeHtml(string $html): string
    {
        return $this->pageRichtextSanitizer->sanitize($this->mediaFigureAttachmentUnwrapper->unwrap($html));
    }
}
