<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\UI\Navigation;

use App\Admin\UI\Navigation\AdminNavigationProvider;
use App\Admin\UI\Navigation\ContributedAdminMenu;
use App\Shared\Application\Navigation\Menu\LiteralLabel;
use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavigationBuilder;
use App\Shared\Application\Navigation\Menu\NavigationProviderInterface;
use App\Shared\Application\Navigation\Menu\NavItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\RouteMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\SubMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Dto\MenuItemDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ContributedAdminMenuTest extends TestCase
{
    public function testWithoutContributionsBothPlacesStayEmpty(): void
    {
        $menu = $this->menu([]);

        self::assertNull($menu->encounterDataSubMenu(), 'The submenu is left out without an entry.');
        self::assertSame([], $menu->dataItems());
    }

    public function testTheEncounterListComesFirstAndPluginEntriesFollowAsFlatLinks(): void
    {
        $menu = $this->menu([
            $this->item('zeta', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Zeta', 'r_zeta'),
            $this->item('alpha', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Alpha'),
            $this->item('alpha-list', 'alpha', 'Alpha list', 'r_alpha_list'),
            $this->item('alpha-deep', 'alpha-list', 'Alpha deep', 'r_alpha_deep'),
            $this->item('beta', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Beta', 'r_beta'),
            $this->item('beta-list', 'beta', 'Beta list', 'r_beta_list'),
            $this->item('encounters', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Encounters', 'r_encounters', weight: -100),
        ]);

        self::assertSame(
            'menu.section.encounter_data[Encounters,Alpha list,Alpha deep,Beta,Beta list,Zeta]',
            $this->describe($menu->encounterDataSubMenu()),
            'A group without route adds only its children; a group with route adds itself first.',
        );
    }

    public function testTheMtsCatalogFollowsTheEncounterListWhileThePluginIsInstalled(): void
    {
        $items = [
            $this->item('plugin', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Another plugin', 'r_plugin'),
            $this->item('encounters', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Encounters', 'r_encounters', weight: -100),
        ];

        self::assertSame(
            'menu.section.encounter_data[Encounters,menu.data.mts_catalog.diagrams,menu.data.mts_catalog.indicators,Another plugin]',
            $this->describe($this->menu($items, mtsCatalogInstalled: true)->encounterDataSubMenu()),
        );
        self::assertSame(
            'menu.section.encounter_data[Encounters,Another plugin]',
            $this->describe($this->menu($items)->encounterDataSubMenu()),
        );
    }

    public function testEntriesWithoutAccessAndGroupsWithoutVisibleLinksAreLeftOut(): void
    {
        $menu = $this->menu([
            $this->item('encounters', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Encounters', 'r_encounters', granted: 'ROLE_ADMIN'),
            $this->item('secret', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Secret', 'r_secret', granted: 'ROLE_OTHER'),
            $this->item('empty', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Empty'),
            $this->item('empty-child', 'empty', 'Hidden', 'r_hidden', granted: 'ROLE_OTHER'),
        ], granted: ['ROLE_ADMIN']);

        self::assertSame('menu.section.encounter_data[Encounters]', $this->describe($menu->encounterDataSubMenu()));
    }

    public function testDataItemsAreLinksForTheEndOfTheDataSubmenu(): void
    {
        $menu = $this->menu([
            $this->item('b', Menu::ADMIN_GROUP_DATA, 'Beta', 'r_beta'),
            $this->item('a', Menu::ADMIN_GROUP_DATA, 'Alpha', 'r_alpha'),
        ]);

        self::assertSame(['route:Alpha', 'route:Beta'], $this->describe($menu->dataItems()));
    }

    /**
     * @param list<RouteMenuItem>|SubMenuItem|null $items
     *
     * @return list<string>|string|null
     */
    private function describe(array|SubMenuItem|null $items): array|string|null
    {
        if (null === $items) {
            return null;
        }

        if ($items instanceof SubMenuItem) {
            $dto = $items->getAsDto();
            self::assertSame(MenuItemDto::TYPE_SUBMENU, $dto->getType());

            return $this->label($dto).'['.implode(',', array_map($this->label(...), $dto->getSubItems())).']';
        }

        return array_map(fn (RouteMenuItem $item): string => 'route:'.$this->label($item->getAsDto()), $items);
    }

    private function label(MenuItemDto $dto): string
    {
        $label = $dto->getLabel();
        self::assertInstanceOf(TranslatableInterface::class, $label);

        return $label->trans($this->translator());
    }

    private function item(string $id, string $parentId, string $label, ?string $route = null, int $weight = 0, ?string $granted = null): NavItem
    {
        return new NavItem(id: $id, parentId: $parentId, label: new LiteralLabel($label), route: $route, grantedAttribute: $granted, weight: $weight);
    }

    /**
     * @param list<NavItem>     $items
     * @param list<string>|null $granted attributes the user holds; null grants everything
     */
    private function menu(array $items, ?array $granted = null, bool $mtsCatalogInstalled = false): ContributedAdminMenu
    {
        $provider = new readonly class($items) implements NavigationProviderInterface {
            /**
             * @param list<NavItem> $items
             */
            public function __construct(private array $items)
            {
            }

            #[\Override]
            public function groups(Menu $menu): array
            {
                return [];
            }

            /** @return list<NavItem> */
            #[\Override]
            public function items(Menu $menu): array
            {
                return Menu::Admin === $menu ? $this->items : [];
            }
        };

        $authorizationChecker = new readonly class($granted) implements AuthorizationCheckerInterface {
            /**
             * @param list<string>|null $granted
             */
            public function __construct(private ?array $granted)
            {
            }

            #[\Override]
            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                return null === $this->granted || \in_array($attribute, $this->granted, true);
            }
        };

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $route): string => $mtsCatalogInstalled || !str_contains($route, '_mts_')
            ? '/'.$route
            : throw new RouteNotFoundException($route));

        return new ContributedAdminMenu(new NavigationBuilder([new AdminNavigationProvider($urlGenerator), $provider], $authorizationChecker, $this->translator()));
    }

    private function translator(): TranslatorInterface
    {
        return new class implements TranslatorInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            #[\Override]
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }

            #[\Override]
            public function getLocale(): string
            {
                return 'en';
            }
        };
    }
}
