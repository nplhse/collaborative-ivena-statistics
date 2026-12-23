<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Page;

use App\Content\Application\Page\PageContentValidator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Rules of the hero and the key figures block (#433).
 */
final class PageContentValidatorHomepageBlocksTest extends PageContentValidatorTestCase
{
    /**
     * @param array<string, mixed> $data
     * @param list<string>         $expected
     */
    #[DataProvider('blocks')]
    public function testReportsTheErrorsOfABlock(string $type, array $data, array $expected): void
    {
        self::assertSame($expected, new PageContentValidator($this->translator())->validate([['type' => $type, 'data' => $data]]));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function blocks(): iterable
    {
        yield 'hero with a title only' => ['hero', ['title' => 'Research together'], []];
        yield 'hero with two buttons' => ['hero', [
            'title' => 'Research together', 'text' => 'Subtitle',
            'buttonLabel' => 'Sign in', 'buttonUrl' => '/login',
            'secondaryButtonLabel' => 'Write to us', 'secondaryButtonUrl' => 'mailto:team@example.org',
        ], []];
        yield 'hero without a title' => ['hero', ['text' => 'Subtitle'], ['Block 1: data.title is required.']];
        yield 'button without an address' => ['hero', ['title' => 'Title', 'buttonLabel' => 'Sign in'], ['Block 1: data.buttonUrl is required.']];
        yield 'second button without a label' => ['hero', ['title' => 'Title', 'secondaryButtonUrl' => '/register'], ['Block 1: data.secondaryButtonLabel is required.']];
        yield 'button with a script address' => ['hero', ['title' => 'Title', 'buttonLabel' => 'Run', 'buttonUrl' => 'javascript:alert(1)'], ['Block 1: page.validation.cards_invalid_link']];

        yield 'one key figure' => ['key_figures', ['figure2' => 'users'], []];
        yield 'all key figures' => ['key_figures', ['figure1' => 'imports', 'figure2' => 'users', 'figure3' => 'hospitals', 'figure4' => 'allocations'], []];
        yield 'no key figure' => ['key_figures', [], ['Block 1: page.validation.key_figures_required']];
        yield 'unknown key figure' => ['key_figures', ['figure1' => 'patients'], ['Block 1: page.validation.key_figures_unknown']];
        yield 'the same key figure twice' => ['key_figures', ['figure1' => 'users', 'figure3' => 'users'], ['Block 1: page.validation.key_figures_duplicate']];
    }
}
