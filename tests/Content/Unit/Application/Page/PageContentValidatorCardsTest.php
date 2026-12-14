<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Page;

use App\Content\Application\Page\PageContentValidator;

/**
 * Card block, subpages block and the help blocks without settings (#1578); "Learn more" block (#1590).
 */
final class PageContentValidatorCardsTest extends PageContentValidatorTestCase
{
    public function testHelpBlocksAndSubpagesBlockNeedNoSettings(): void
    {
        $validator = new PageContentValidator($this->translator());

        self::assertSame([], $validator->validate([
            ['type' => 'help_search', 'data' => []],
            ['type' => 'help_topics', 'data' => []],
            ['type' => 'child_pages', 'data' => []],
            ['type' => 'child_pages', 'data' => ['numbered' => true]],
        ]));
        self::assertSame(['Block 1: page.validation.child_pages_numbered_must_be_bool'], $validator->validate([
            ['type' => 'child_pages', 'data' => ['numbered' => 'yes']],
        ]));
    }

    public function testValidCards(): void
    {
        $validator = new PageContentValidator($this->translator());

        self::assertSame([], $validator->validate([[
            'type' => 'cards',
            'data' => ['items' => [
                ['title' => 'Hospital staff', 'html' => '<p>Start here.</p>'],
                ['icon' => 'tabler:building-hospital', 'title' => 'Decision-makers', 'html' => '<p>Read this.</p>', 'linkUrl' => '/help/about', 'linkLabel' => 'About'],
                ['title' => 'Researchers', 'html' => '<p>Data.</p>', 'linkUrl' => 'https://example.org/paper'],
                ['title' => 'Anchor', 'html' => '<p>Jump.</p>', 'linkUrl' => '#contact'],
            ]],
        ]]));
    }

    public function testCardsNeedOneToFourItemsWithTitleAndText(): void
    {
        $validator = new PageContentValidator($this->translator());

        self::assertSame(['Block 1: page.validation.cards_items_required'], $validator->validate([
            ['type' => 'cards', 'data' => ['items' => []]],
        ]));

        $card = ['title' => 'Card', 'html' => '<p>Text</p>'];
        self::assertSame(['Block 1: page.validation.cards_too_many'], $validator->validate([
            ['type' => 'cards', 'data' => ['items' => [$card, $card, $card, $card, $card]]],
        ]));

        self::assertSame([
            'Block 1 card 1: data.html is required.',
            'Block 1 card 2: data.title is required.',
        ], $validator->validate([
            ['type' => 'cards', 'data' => ['items' => [['title' => 'Only a title'], ['html' => '<p>Only text</p>']]]],
        ]));
    }

    public function testCardIconsAndLinksAreChecked(): void
    {
        $validator = new PageContentValidator($this->translator());

        self::assertSame([
            'Block 1 card 1: page.validation.cards_invalid_icon',
            'Block 1 card 2: page.validation.cards_invalid_link',
            'Block 1 card 3: page.validation.cards_invalid_link',
            'Block 1 card 4: data.linkUrl is required.',
        ], $validator->validate([[
            'type' => 'cards',
            'data' => ['items' => [
                ['icon' => 'info circle', 'title' => 'A', 'html' => '<p>A</p>'],
                ['title' => 'B', 'html' => '<p>B</p>', 'linkUrl' => 'javascript:alert(1)'],
                ['title' => 'C', 'html' => '<p>C</p>', 'linkUrl' => '//evil.example'],
                ['title' => 'D', 'html' => '<p>D</p>', 'linkLabel' => 'Link without target'],
            ]],
        ]]));
    }

    public function testACardMustBeAnObject(): void
    {
        self::assertSame(['Block 1 card 1: must be an object.'], new PageContentValidator($this->translator())->validate([
            ['type' => 'cards', 'data' => ['items' => ['not a card']]],
        ]));
    }

    public function testReadMoreNeedsOneToEightLinksWithAValidAddress(): void
    {
        $validator = new PageContentValidator($this->translator());

        self::assertSame([], $validator->validate([[
            'type' => 'read_more',
            'data' => ['title' => '', 'items' => [
                ['linkUrl' => '/help/importing'],
                ['linkUrl' => 'https://example.org/paper', 'linkLabel' => 'Paper'],
            ]],
        ]]));
        self::assertSame(['Block 1: page.validation.read_more_items_required'], $validator->validate([
            ['type' => 'read_more', 'data' => []],
        ]));
        self::assertSame(['Block 1: page.validation.read_more_too_many'], $validator->validate([
            ['type' => 'read_more', 'data' => ['items' => array_fill(0, 9, ['linkUrl' => '/help'])]],
        ]));
        self::assertSame([
            'Block 1: data.title is required.',
            'Block 1 link 1: data.linkUrl is required.',
            'Block 1 link 2: page.validation.cards_invalid_link',
            'Block 1 link 3: must be an object.',
        ], $validator->validate([[
            'type' => 'read_more',
            'data' => ['title' => 5, 'items' => [['linkLabel' => 'No address'], ['linkUrl' => 'javascript:alert(1)'], 'not a link']],
        ]]));
    }
}
