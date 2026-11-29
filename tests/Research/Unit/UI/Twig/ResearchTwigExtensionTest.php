<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\UI\Twig;

use App\Research\UI\Twig\ResearchTwigExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SQL of an export query is written by people and shown as safe HTML (ADR 045), so the filter has to escape it.
 */
final class ResearchTwigExtensionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function markupInSql(): iterable
    {
        yield 'a string literal' => ["SELECT '<script>alert(1)</script>' AS x", "'&lt;script&gt;alert(1)&lt;/script&gt;'"];
        yield 'a comment' => ['SELECT 1 AS x -- </pre><b>bold</b>', '-- &lt;/pre&gt;&lt;b&gt;bold&lt;/b&gt;'];
        yield 'a quoted identifier' => ['SELECT 1 AS "<i>"', '&quot;&lt;i&gt;&quot;'];
    }

    #[DataProvider('markupInSql')]
    public function testMarkupInTheSqlIsEscaped(string $sql, string $escaped): void
    {
        $html = new ResearchTwigExtension()->formatSql($sql);

        self::assertStringContainsString($escaped, $html);
    }

    public function testTheOnlyMarkupIsThatOfTheHighlighter(): void
    {
        $html = new ResearchTwigExtension()->formatSql("SELECT '<script>alert(1)</script>' AS x -- </pre><b>bold</b>");

        self::assertSame(['pre', 'span', '/span', '/pre'], $this->tags($html));
    }

    public function testKeywordsAndLiteralsAreHighlightedWithThemeClasses(): void
    {
        $html = new ResearchTwigExtension()->formatSql("SELECT 'a' AS x");

        self::assertStringContainsString('<span class="fw-bold text-blue">SELECT</span>', $html);
        self::assertStringContainsString('<span class="text-green">\'a\'</span>', $html);
    }

    /**
     * The distinct HTML tags in the output, in the order they first appear.
     *
     * @return list<string>
     */
    private function tags(string $html): array
    {
        preg_match_all('#<(/?[a-z]+)#', $html, $matches);

        return array_values(array_unique($matches[1]));
    }
}
