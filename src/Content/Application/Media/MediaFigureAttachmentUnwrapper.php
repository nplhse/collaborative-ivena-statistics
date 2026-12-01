<?php

declare(strict_types=1);

namespace App\Content\Application\Media;

/**
 * Restores media image snippets that the admin rich-text editor carries as Trix content attachments (#2078).
 *
 * The editor wraps each snippet from {@see MediaImageFigureHtmlBuilder} in
 * `<figure data-trix-attachment="{&quot;content&quot;:…}" data-trix-content-type="…">`, because Trix would otherwise
 * rebuild the image and drop its classes, link, alt text and size. This puts the original snippet back. Trix keeps
 * attachments inside a paragraph, and the HTML parser closes that paragraph before the figure, so the empty
 * paragraphs this leaves around the figure are removed as well. HTML without such an attachment is returned as it is.
 */
final readonly class MediaFigureAttachmentUnwrapper
{
    public const string CONTENT_TYPE = 'application/vnd.cois.media-figure';

    public function unwrap(string $html): string
    {
        if (!str_contains($html, self::CONTENT_TYPE)) {
            return $html;
        }

        $document = \Dom\HTMLDocument::createFromString(
            '<!DOCTYPE html><html><body>'.$html.'</body></html>',
            LIBXML_NOERROR,
            'UTF-8',
        );
        $body = $document->body;
        if (!$body instanceof \Dom\HTMLElement) {
            return $html;
        }

        $attachments = $body->querySelectorAll(\sprintf('figure[data-trix-content-type="%s"]', self::CONTENT_TYPE));
        foreach ($attachments as $attachment) {
            $this->replaceWithSnippet($document, $attachment);
        }

        return $body->innerHTML;
    }

    private function replaceWithSnippet(\Dom\HTMLDocument $document, \Dom\Element $attachment): void
    {
        $snippet = $this->snippetOf($attachment);
        $parent = $attachment->parentNode;
        if (null === $snippet || !$parent instanceof \Dom\Node) {
            return;
        }

        $this->removeIfEmptyParagraph($attachment->previousSibling);
        $this->rewrapTrailingText($document, $attachment);

        $container = $document->createElement('div');
        $container->innerHTML = $snippet;
        foreach (iterator_to_array($container->childNodes) as $node) {
            $parent->insertBefore($node, $attachment);
        }
        $attachment->remove();
    }

    private function snippetOf(\Dom\Element $attachment): ?string
    {
        try {
            $attributes = json_decode((string) $attachment->getAttribute('data-trix-attachment'), true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $content = \is_array($attributes) ? ($attributes['content'] ?? null) : null;

        return \is_string($content) && '' !== trim($content) ? $content : null;
    }

    /**
     * Text after an attachment in the middle of a paragraph ends up loose after the figure, followed by the empty
     * paragraph of the stray closing tag. Puts that text back into a paragraph, or drops the empty paragraph.
     */
    private function rewrapTrailingText(\Dom\HTMLDocument $document, \Dom\Element $attachment): void
    {
        $trailing = [];
        $node = $attachment->nextSibling;
        while ($node instanceof \Dom\Node && !$this->isBlock($node)) {
            $trailing[] = $node;
            $node = $node->nextSibling;
        }

        $hasText = [] !== array_filter($trailing, static fn (\Dom\Node $item): bool => '' !== trim((string) $item->textContent) || $item instanceof \Dom\Element);
        $emptyParagraph = $node instanceof \Dom\Element && 'P' === $node->tagName && !$node->hasChildNodes() ? $node : null;

        if (!$hasText) {
            $emptyParagraph?->remove();

            return;
        }

        $paragraph = $emptyParagraph ?? $document->createElement('p');
        if (!$emptyParagraph instanceof \Dom\Element) {
            $attachment->parentNode?->insertBefore($paragraph, $node);
        }
        foreach ($trailing as $item) {
            $paragraph->appendChild($item);
        }
    }

    private function isBlock(\Dom\Node $node): bool
    {
        return $node instanceof \Dom\Element
            && \in_array($node->tagName, ['P', 'FIGURE', 'UL', 'OL', 'BLOCKQUOTE', 'PRE', 'DIV', 'TABLE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6'], true);
    }

    private function removeIfEmptyParagraph(?\Dom\Node $node): void
    {
        if ($node instanceof \Dom\Element && 'P' === $node->tagName && !$node->hasChildNodes()) {
            $node->remove();
        }
    }
}
