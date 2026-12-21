<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Page;

use App\Content\Application\Media\MediaFigureAttachmentUnwrapper;
use App\Content\Application\Media\MediaImageFigureHtmlBuilder;
use App\Content\Application\Page\PageContentSanitizer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the `page_richtext` sanitizer configuration (`html_sanitizer` in config/packages/framework.yaml) behind the
 * page content; which blocks and fields are sanitized is covered by
 * {@see \App\Tests\Content\Unit\Application\Page\PageContentSanitizerTest}.
 */
final class PageContentSanitizerTest extends KernelTestCase
{
    private PageContentSanitizer $sanitizer;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->sanitizer = self::getContainer()->get(PageContentSanitizer::class);
    }

    public function testKeepsTheMarkupTheEditorAndMediaSnippetsProduce(): void
    {
        $raw = "<p>Absatz</p>\n<h2>Überschrift</h2>\n<ul><li>Punkt</li></ul>"
            .'<div>Zeile mit <strong>Fett</strong></div>'
            .'<p>Start <a href="/help">here</a></p>'
            .'<a href="/uploads/media/sample.png" data-fslightbox="content-gallery"><img src="/uploads/media/sample.png" alt="Sample"></a>';

        $content = $this->sanitizer->sanitize([['type' => 'richtext', 'data' => ['html' => $raw]]]);

        $html = (string) $content[0]['data']['html'];
        self::assertStringContainsString('<p>Absatz</p>', $html);
        self::assertStringContainsString('<h2>', $html);
        self::assertStringContainsString('<li>Punkt</li>', $html);
        self::assertStringContainsString('<div>', $html);
        self::assertStringContainsString('<strong>Fett</strong>', $html);
        self::assertStringContainsString('href="/help"', $html);
        self::assertStringContainsString('data-fslightbox="content-gallery"', $html);
        self::assertStringContainsString('<img', $html);
        self::assertStringContainsString('src="/uploads/media/sample.png"', $html);
        self::assertStringContainsString('alt="Sample"', $html);
    }

    public function testStoresAMediaSnippetFromTheEditorAsTheOriginalFigure(): void
    {
        $snippet = new MediaImageFigureHtmlBuilder()->build('/uploads/media/sample.png', 'Sample & co', 'md', 'left', 800, 600);
        $snippet = str_replace('</figure>', '<figcaption>Age &amp; urgency</figcaption></figure>', $snippet);
        $json = json_encode(['content' => $snippet, 'contentType' => MediaFigureAttachmentUnwrapper::CONTENT_TYPE], JSON_THROW_ON_ERROR);
        $attachment = '<figure data-trix-attachment="'.htmlspecialchars($json, ENT_QUOTES | ENT_HTML5).'" data-trix-content-type="'
            .MediaFigureAttachmentUnwrapper::CONTENT_TYPE.'" class="attachment attachment--content">'
            .'<figure class="rendered"><img src="/uploads/media/sample.png"></figure><figcaption class="attachment__caption"></figcaption></figure>';

        $content = $this->sanitizer->sanitize([['type' => 'richtext', 'data' => ['html' => '<p>Before</p><p>'.$attachment.'</p><p>After</p>']]]);

        self::assertSame(
            '<p>Before</p>'
            .'<figure class="card card-sm page-content-image page-content-image--size-md mb-0 page-content-image--float-left float-start me-3 mb-3">'
            .'<a href="/uploads/media/sample.png" data-fslightbox="content-gallery" class="d-block page-content-image__link" rel="noopener noreferrer">'
            .'<img class="card-img-top" src="/uploads/media/sample.png" alt="Sample &amp; co" width="800" height="600" loading="lazy" /></a><figcaption>Age &amp; urgency</figcaption></figure>'
            .'<p>After</p>',
            $content[0]['data']['html'],
        );
    }

    public function testRemovesScripts(): void
    {
        $content = $this->sanitizer->sanitize([['type' => 'richtext', 'data' => ['html' => '<p>Notice</p><script>alert(1)</script>']]]);

        $html = (string) $content[0]['data']['html'];
        self::assertStringContainsString('Notice', $html);
        self::assertStringNotContainsString('script', $html);
    }
}
