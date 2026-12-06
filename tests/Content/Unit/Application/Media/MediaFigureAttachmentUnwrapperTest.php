<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Media;

use App\Content\Application\Media\MediaFigureAttachmentUnwrapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The admin editor carries media snippets as Trix content attachments; these tests feed the markup Trix serializes
 * and expect the original snippet back, as a top-level figure (#2078).
 */
final class MediaFigureAttachmentUnwrapperTest extends TestCase
{
    private const string SNIPPET = '<figure class="card page-content-image"><a href="/m/x.jpg" data-fslightbox="content-gallery">'
        .'<img src="/m/x.jpg" alt="Tom &amp; Jerry" width="10" height="5" loading="lazy"></a></figure>';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function serializedEditorHtml(): iterable
    {
        $attachment = self::attachment(self::SNIPPET);

        yield 'own paragraph' => [
            '<p>Before</p><p>'.$attachment.'</p><p>After</p>',
            '<p>Before</p>'.self::SNIPPET.'<p>After</p>',
        ];
        yield 'top level, as the editor script stores an unchanged snippet' => [
            $attachment,
            self::SNIPPET,
        ];
        yield 'middle of a paragraph' => [
            '<p>Text '.$attachment.' more</p>',
            '<p>Text </p>'.self::SNIPPET.'<p> more</p>',
        ];
        yield 'two in one paragraph, followed by a list' => [
            '<p>A '.$attachment.' B '.$attachment.'</p><ul><li>x</li></ul>',
            '<p>A </p>'.self::SNIPPET.'<p> B </p>'.self::SNIPPET.'<ul><li>x</li></ul>',
        ];
    }

    #[DataProvider('serializedEditorHtml')]
    public function testPutsTheOriginalSnippetBackWithoutEmptyParagraphs(string $html, string $expected): void
    {
        self::assertSame($expected, new MediaFigureAttachmentUnwrapper()->unwrap($html));
    }

    public function testReturnsHtmlWithoutAttachmentsUnchanged(): void
    {
        $html = "<p>Text &amp; <b>bold</b><br>\n</p><div>legacy</div>";

        self::assertSame($html, new MediaFigureAttachmentUnwrapper()->unwrap($html));
    }

    public function testLeavesAnAttachmentWithoutSnippetInPlace(): void
    {
        $html = '<figure data-trix-attachment="{&quot;content&quot;:&quot;&quot;}" data-trix-content-type="'
            .MediaFigureAttachmentUnwrapper::CONTENT_TYPE.'"><img src="/m/x.jpg"></figure>';

        self::assertSame($html, new MediaFigureAttachmentUnwrapper()->unwrap($html));
    }

    public function testLeavesAnAttachmentWithBrokenJsonInPlace(): void
    {
        $html = '<figure data-trix-attachment="{&quot;content&quot;:" data-trix-content-type="'
            .MediaFigureAttachmentUnwrapper::CONTENT_TYPE.'"><img src="/m/x.jpg"></figure>';

        self::assertSame($html, new MediaFigureAttachmentUnwrapper()->unwrap($html));
    }

    public function testLeavesOtherTrixAttachmentsAlone(): void
    {
        $html = '<figure data-trix-attachment="{&quot;content&quot;:&quot;&lt;b&gt;x&lt;/b&gt;&quot;}" '
            .'data-trix-content-type="image/png"><img src="/m/x.png"></figure>';

        self::assertSame($html, new MediaFigureAttachmentUnwrapper()->unwrap($html));
    }

    /**
     * Markup as Trix serializes a content attachment: the JSON in an attribute, a rendered copy and a caption.
     */
    private static function attachment(string $snippet): string
    {
        $json = json_encode(['content' => $snippet, 'contentType' => MediaFigureAttachmentUnwrapper::CONTENT_TYPE], JSON_THROW_ON_ERROR);

        return '<figure data-trix-attachment="'.htmlspecialchars($json, ENT_QUOTES | ENT_HTML5).'" data-trix-content-type="'
            .MediaFigureAttachmentUnwrapper::CONTENT_TYPE.'" class="attachment attachment--content">'
            .'<figure class="rendered"><img src="/m/x.jpg"></figure><figcaption class="attachment__caption"></figcaption></figure>';
    }
}
