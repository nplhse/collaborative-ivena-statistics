<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Page;

use App\Content\Application\Page\PageContentBlockDataNormalizer;
use PHPUnit\Framework\TestCase;

final class PageContentBlockDataNormalizerTest extends TestCase
{
    public function testStripsFieldsNotMatchingBlockType(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'image',
                'enabled' => true,
                'data' => [
                    'html' => '<p>legacy</p>',
                    'alt' => 'Alt text',
                    'src' => '/uploads/media/x.png',
                ],
            ],
        ]);

        self::assertSame([
            [
                'type' => 'image',
                'enabled' => true,
                'data' => [
                    'alt' => 'Alt text',
                    'src' => '/uploads/media/x.png',
                    'size' => 'auto',
                    'float' => 'none',
                ],
            ],
        ], $normalized);
    }

    public function testNormalizesHeadlineBlockFields(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'headline',
                'data' => [
                    'text' => 'Section title',
                    'level' => 'h3',
                    'align' => 'center',
                    'spacingBefore' => 'sm',
                    'spacingAfter' => 'lg',
                    'html' => '<p>ignored</p>',
                ],
            ],
        ]);

        self::assertSame([
            [
                'type' => 'headline',
                'data' => [
                    'text' => 'Section title',
                    'level' => 'h3',
                    'align' => 'center',
                    'spacingBefore' => 'sm',
                    'spacingAfter' => 'lg',
                ],
            ],
        ], $normalized);
    }

    public function testNormalizesAccordionItems(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'accordion',
                'data' => [
                    'items' => [
                        [
                            'title' => 'Question',
                            'html' => '<p>Answer</p>',
                            'openByDefault' => true,
                            'extra' => 'ignored',
                        ],
                        'invalid-item',
                    ],
                ],
            ],
        ]);

        self::assertSame([
            [
                'type' => 'accordion',
                'data' => [
                    'items' => [
                        [
                            'title' => 'Question',
                            'html' => '<p>Answer</p>',
                            'openByDefault' => true,
                        ],
                    ],
                ],
            ],
        ], $normalized);
    }

    public function testNormalizesImageSizeAndFloat(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'image',
                'data' => [
                    'src' => '/img.jpg',
                    'alt' => 'Alt',
                    'size' => 'md',
                    'float' => 'right',
                    'widthMode' => 'percent',
                    'widthPercent' => 50,
                ],
            ],
        ]);

        self::assertSame([
            [
                'type' => 'image',
                'data' => [
                    'src' => '/img.jpg',
                    'alt' => 'Alt',
                    'size' => 'md',
                    'float' => 'right',
                ],
            ],
        ], $normalized);
    }

    public function testNormalizesLegacyImageWidthPresetToSize(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'image',
                'data' => [
                    'src' => '/img.jpg',
                    'alt' => 'Alt',
                    'widthPreset' => 'sm',
                ],
            ],
        ]);

        self::assertSame('sm', $normalized[0]['data']['size']);
    }

    public function testSkipsNonArrayBlocks(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            'invalid-block',
            [
                'type' => 'quote',
                'data' => ['text' => 'Quote'],
            ],
        ]);

        self::assertSame([
            [
                'type' => 'quote',
                'data' => ['text' => 'Quote'],
            ],
        ], $normalized);
    }

    public function testDefaultsMissingTypeToRichtext(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'data' => ['html' => '<p>Fallback</p>'],
            ],
        ]);

        self::assertSame([
            [
                'type' => 'richtext',
                'data' => ['html' => '<p>Fallback</p>'],
            ],
        ], $normalized);
    }

    public function testNormalizesInvalidImageFloatToNone(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'image',
                'data' => [
                    'src' => '/img.jpg',
                    'alt' => 'Alt',
                    'float' => 'center',
                ],
            ],
        ]);

        self::assertSame('none', $normalized[0]['data']['float']);
    }

    public function testNormalizesLegacyWidthPresetMdToSize(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'image',
                'data' => [
                    'src' => '/img.jpg',
                    'alt' => 'Alt',
                    'widthPreset' => 'md',
                ],
            ],
        ]);

        self::assertSame('md', $normalized[0]['data']['size']);
    }

    public function testNormalizesLegacyWidthPresetLgToSize(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'image',
                'data' => [
                    'src' => '/img.jpg',
                    'alt' => 'Alt',
                    'widthPreset' => 'lg',
                ],
            ],
        ]);

        self::assertSame('lg', $normalized[0]['data']['size']);
    }

    public function testPreservesImageWidthAndHeightFields(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'image',
                'data' => [
                    'src' => '/uploads/media/photo.png',
                    'alt' => 'Alt',
                    'size' => 'auto',
                    'width' => 640,
                    'height' => 480,
                ],
            ],
        ]);

        self::assertSame(640, $normalized[0]['data']['width']);
        self::assertSame(480, $normalized[0]['data']['height']);
    }

    public function testNormalizesAccordionItemsToEmptyListWhenInvalid(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'accordion',
                'data' => [
                    'items' => 'invalid',
                ],
            ],
        ]);

        self::assertSame([], $normalized[0]['data']['items']);
    }

    public function testUnknownBlockTypeProducesEmptyData(): void
    {
        $sut = new PageContentBlockDataNormalizer();

        $normalized = $sut->normalize([
            [
                'type' => 'unknown',
                'data' => ['foo' => 'bar'],
            ],
        ]);

        self::assertSame([
            [
                'type' => 'unknown',
                'data' => [],
            ],
        ], $normalized);
    }

    public function testCardItemsAreTrimmedAndEmptyCardsDropped(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([
            [
                'type' => 'cards',
                'data' => ['items' => [
                    ['icon' => ' tabler:user ', 'title' => ' Staff ', 'html' => '<p>Start</p>', 'linkUrl' => '', 'linkLabel' => '', 'extra' => 'dropped'],
                    ['title' => ' ', 'html' => ''],
                    'not a card',
                ]],
            ],
            ['type' => 'child_pages', 'data' => ['numbered' => '1', 'other' => 'dropped']],
            ['type' => 'child_pages', 'data' => []],
        ]);

        self::assertSame([
            ['type' => 'cards', 'data' => ['items' => [
                ['icon' => 'tabler:user', 'title' => 'Staff', 'html' => '<p>Start</p>', 'linkUrl' => '', 'linkLabel' => ''],
            ]]],
            ['type' => 'child_pages', 'data' => ['numbered' => true]],
            ['type' => 'child_pages', 'data' => ['numbered' => false]],
        ], $normalized);
    }

    public function testCardItemsThatAreNotAListBecomeEmpty(): void
    {
        self::assertSame(
            [['type' => 'cards', 'data' => ['items' => []]]],
            new PageContentBlockDataNormalizer()->normalize([['type' => 'cards', 'data' => ['items' => 'not a list']]]),
        );
    }

    public function testNormalizesReadMoreLinks(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([[
            'type' => 'read_more',
            'data' => [
                'title' => ' More ',
                'html' => '<p>dropped</p>',
                'items' => [
                    ['linkUrl' => ' /help/importing ', 'linkLabel' => '', 'icon' => 'dropped'],
                    ['linkUrl' => '', 'linkLabel' => ''],
                    'not a link',
                ],
            ],
        ]]);

        self::assertSame([[
            'type' => 'read_more',
            'data' => ['title' => ' More ', 'items' => [['linkUrl' => '/help/importing', 'linkLabel' => '']]],
        ]], $normalized);
    }

    public function testDropsAReadMoreHeadingThatIsNoText(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([[
            'type' => 'read_more',
            'data' => ['title' => null, 'items' => [['linkUrl' => '/help']]],
        ]]);

        self::assertSame([[
            'type' => 'read_more',
            'data' => ['items' => [['linkUrl' => '/help']]],
        ]], $normalized);
    }
}
