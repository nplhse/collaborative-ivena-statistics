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

    public function testPluginsKeepTheirTrimmedFieldsAndEmptyOnesAreDropped(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([[
            'type' => 'plugins',
            'data' => ['html' => '<p>dropped</p>', 'items' => [
                ['title' => ' ED Visits ', 'text' => 'Links visits.', 'linkUrl' => ' https://example.org/repo ', 'package' => '', 'icon' => 'tabler:puzzle', 'html' => 'dropped', 'release' => 'v1.0.0', 'releasedAt' => '2026-02-31', 'fetchedAt' => '2027-01-02'],
                ['title' => ' ', 'text' => null],
            ]],
        ]]);

        self::assertSame([[
            'type' => 'plugins',
            'data' => ['items' => [['icon' => 'tabler:puzzle', 'title' => 'ED Visits', 'text' => 'Links visits.', 'linkUrl' => 'https://example.org/repo', 'release' => 'v1.0.0', 'fetchedAt' => '2027-01-02']]],
        ]], $normalized);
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

    public function testKeepsOnlyTheFilledFieldsOfAHero(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([[
            'type' => 'hero',
            'data' => ['title' => ' Research together ', 'text' => null, 'buttonLabel' => 'Join', 'buttonUrl' => ' /register ', 'secondaryButtonLabel' => '', 'html' => '<p>dropped</p>'],
        ]]);

        self::assertSame([[
            'type' => 'hero',
            'data' => ['title' => 'Research together', 'buttonLabel' => 'Join', 'buttonUrl' => '/register'],
        ]], $normalized);
    }

    public function testKeepsTheChosenKeyFigures(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([[
            'type' => 'key_figures',
            'data' => ['figure1' => 'hospitals', 'figure2' => null, 'figure3' => 'users', 'figure5' => 'imports'],
        ]]);

        self::assertSame([['type' => 'key_figures', 'data' => ['figure1' => 'hospitals', 'figure3' => 'users']]], $normalized);
    }

    public function testAStatisticKeepsItsTextsAndTheViewAsANumber(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([
            ['type' => 'statistic', 'data' => ['title' => ' Our numbers ', 'text' => null, 'viewId' => '12', 'html' => 'x']],
            ['type' => 'statistic', 'data' => ['title' => 'Without a view', 'viewId' => null]],
        ]);

        self::assertSame([
            ['type' => 'statistic', 'data' => ['title' => 'Our numbers', 'viewId' => 12]],
            ['type' => 'statistic', 'data' => ['title' => 'Without a view']],
        ], $normalized);
    }

    public function testStoresTheGreyBackgroundOnlyWhenItIsSet(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([
            ['type' => 'quote', 'enabled' => true, 'shaded' => true, 'data' => ['text' => 'Grey']],
            ['type' => 'quote', 'enabled' => true, 'shaded' => false, 'data' => ['text' => 'White']],
        ]);

        self::assertSame([
            ['type' => 'quote', 'enabled' => true, 'shaded' => true, 'data' => ['text' => 'Grey']],
            ['type' => 'quote', 'enabled' => true, 'data' => ['text' => 'White']],
        ], $normalized);
    }

    public function testFeaturesGetDefaultsAndLoseEmptyRowsAndUnknownFields(): void
    {
        $normalized = new PageContentBlockDataNormalizer()->normalize([
            ['type' => 'features', 'data' => [
                'title' => ' Strengths ',
                'text' => null,
                'layout' => 'mosaic',
                'items' => [
                    ['icon' => null, 'title' => ' Explore ', 'text' => 'Filter', 'unknown' => 'x'],
                    ['icon' => '', 'title' => '', 'text' => null],
                ],
                'media' => [
                    ['mediaId' => 3, 'src' => '/media/x.png', 'alt' => 'Chart', 'caption' => null, 'unknown' => 'x'],
                    ['mediaId' => '', 'alt' => '', 'caption' => null],
                ],
            ]],
        ]);

        self::assertSame([
            'title' => 'Strengths',
            'layout' => 'grid',
            'mediaPosition' => 'right',
            'items' => [['title' => 'Explore', 'text' => 'Filter']],
            'media' => [['mediaId' => 3, 'src' => '/media/x.png', 'alt' => 'Chart']],
        ], $normalized[0]['data']);
    }
}
