<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Form;

use App\Admin\UI\Form\PageContentBlockErrors;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Messages of one block in the page editor (#967): content rules of PageContentValidator (tested in tests/Content),
 * errors of preparing the block and icons the icon set does not know (#1578, #1589). Real services, no rows: the
 * media cases only look up ids that do not exist, but they need the test database.
 */
#[ResetDatabase]
final class PageContentBlockErrorsTest extends KernelTestCase
{
    private const string UNKNOWN_ICON = 'tabler:does-not-exist-anywhere';

    /**
     * @param list<string> $expected
     */
    #[DataProvider('blocks')]
    public function testMessagesOfABlock(int $position, mixed $block, array $expected): void
    {
        $errors = self::getContainer()->get(PageContentBlockErrors::class);

        self::assertSame($expected, $errors->at($position, $block));
    }

    /**
     * @return iterable<string, array{int, mixed, list<string>}>
     */
    public static function blocks(): iterable
    {
        $unknownIcon = 'The icon “'.self::UNKNOWN_ICON.'” does not exist.';

        yield 'valid quote' => [1, self::block('quote', ['text' => 'Quote']), []];
        yield 'content rule, numbered by the visible position' => [3, self::block('quote', ['text' => '']), ['Block 3: data.text is required.']];
        yield 'not a block' => [2, 'not a block', ['Block 2: must be an object.']];
        yield 'PDF link without a file' => [1, self::block('cta', ['headline' => 'Join', 'buttonLabel' => 'Open', 'linkType' => 'media']), ['Block 1: CTA block with linkType "media" requires mediaId.']];
        yield 'PDF link to a deleted file' => [1, self::block('cta', ['headline' => 'Join', 'buttonLabel' => 'Open', 'linkType' => 'media', 'mediaId' => 999999]), ['Block 1: Media with id 999999 not found.']];
        yield 'unknown custom highlight icon' => [1, self::highlight('custom', self::UNKNOWN_ICON), ['Block 1: '.$unknownIcon]];
        yield 'known custom highlight icon' => [1, self::highlight('custom', 'tabler:info-circle'), []];
        yield 'icon of a highlight with an automatic icon is not checked' => [1, self::highlight('auto', self::UNKNOWN_ICON), []];
        yield 'unknown icon of the second card' => [2, self::cards('tabler:user', self::UNKNOWN_ICON), ['Block 2 card 2: '.$unknownIcon]];
        yield 'unknown icon of a plugin' => [1, self::block('plugins', ['items' => [['icon' => self::UNKNOWN_ICON, 'title' => 'Plugin', 'text' => 'Text', 'linkUrl' => 'https://example.org']]]), ['Block 1 plugin 1: '.$unknownIcon]];
        yield 'unknown icon of a features entry' => [1, self::block('features', ['items' => [['icon' => self::UNKNOWN_ICON, 'title' => 'Entry']]]), ['Block 1 item 1: '.$unknownIcon]];
        yield 'known card icons' => [1, self::cards('tabler:user', 'tabler:info-circle'), []];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{type: string, enabled: bool, data: array<string, mixed>}
     */
    private static function block(string $type, array $data): array
    {
        return ['type' => $type, 'enabled' => true, 'data' => $data];
    }

    /**
     * @return array{type: string, enabled: bool, data: array<string, mixed>}
     */
    private static function highlight(string $iconMode, string $icon): array
    {
        return self::block('highlight', ['variant' => 'info', 'iconMode' => $iconMode, 'icon' => $icon, 'html' => '<p>Note</p>']);
    }

    /**
     * @return array{type: string, enabled: bool, data: array<string, mixed>}
     */
    private static function cards(string ...$icons): array
    {
        return self::block('cards', ['items' => array_map(
            static fn (string $icon): array => ['icon' => $icon, 'title' => 'Card', 'html' => '<p>Text</p>'],
            array_values($icons),
        )]);
    }
}
