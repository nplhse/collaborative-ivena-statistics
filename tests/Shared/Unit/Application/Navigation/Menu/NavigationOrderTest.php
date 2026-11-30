<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Navigation\Menu;

use App\Shared\Application\Navigation\Menu\NavGroup;
use App\Shared\Application\Navigation\Menu\NavigationOrder;
use App\Shared\Application\Navigation\Menu\NavItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The order of one menu level (ADR 035): weight ascending, then the translated label in the current locale,
 * then the id.
 */
final class NavigationOrderTest extends TestCase
{
    /** Translations of the stub translator; other keys translate to themselves. */
    private const array TRANSLATIONS = [
        'nav.zebra' => 'Apfel',
        'nav.apple' => 'Zebra',
    ];

    /**
     * @param list<NavGroup|NavItem> $entries
     * @param list<string>           $expectedIds
     */
    #[DataProvider('orderProvider')]
    public function testSortsByWeightThenTranslatedLabelThenId(array $entries, array $expectedIds): void
    {
        $order = new NavigationOrder($this->translator('de'));

        $sorted = $order->sort($entries);

        self::assertSame($expectedIds, array_map(static fn (NavGroup|NavItem $entry): string => $entry->id, $sorted));
    }

    /**
     * @return iterable<string, array{list<NavGroup|NavItem>, list<string>}>
     */
    public static function orderProvider(): iterable
    {
        yield 'no entries' => [[], []];
        yield 'lower weight first, whatever the label' => [
            [self::item('a', 'A', 10), self::item('b', 'Z', -5)],
            ['b', 'a'],
        ];
        yield 'equal weight: the translated label, not the key' => [
            [self::item('first', 'nav.apple'), self::item('second', 'nav.zebra')],
            ['second', 'first'],
        ];
        yield 'equal weight: German collation sorts "Ärzte" with A' => [
            [self::item('reports', 'Berichte'), self::item('doctors', 'Ärzte')],
            ['doctors', 'reports'],
        ];
        yield 'equal weight and label: the id' => [
            [self::item('x2', 'Gleich'), self::item('x1', 'Gleich')],
            ['x1', 'x2'],
        ];
        yield 'a group without label sorts before labelled groups of the same weight' => [
            [new NavGroup('named', new TranslatableMessage('Analysen')), new NavGroup('plain')],
            ['plain', 'named'],
        ];
        yield 'weight decides between groups' => [
            [new NavGroup('later', new TranslatableMessage('A'), 10), new NavGroup('first', new TranslatableMessage('B'))],
            ['first', 'later'],
        ];
    }

    private static function item(string $id, string $label, int $weight = 0): NavItem
    {
        return new NavItem($id, 'group', new TranslatableMessage($label), 'r_'.$id, weight: $weight);
    }

    private function translator(string $locale): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('getLocale')->willReturn($locale);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => self::TRANSLATIONS[$id] ?? $id);

        return $translator;
    }
}
