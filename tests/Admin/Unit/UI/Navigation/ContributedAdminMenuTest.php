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
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\SectionMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Config\Menu\SubMenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Dto\MenuItemDto;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ContributedAdminMenuTest extends TestCase
{
    public function testWithoutContributionsBothPlacesStayEmpty(): void
    {
        $menu = $this->menu([]);

        self::assertSame([], $menu->encounterDataSection(), 'The section is left out without an entry.');
        self::assertSame([], $menu->dataItems());
    }

    public function testTheEncounterListComesFirstAndPluginEntriesFollowAlphabetically(): void
    {
        $menu = $this->menu([
            $this->item('zeta', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Zeta', 'r_zeta'),
            $this->item('alpha', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Alpha'),
            $this->item('alpha-list', 'alpha', 'Alpha list', 'r_alpha_list'),
            $this->item('encounters', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Encounters', 'r_encounters', weight: -100),
        ]);

        self::assertSame(
            ['section', 'route:Encounters', 'submenu:Alpha[Alpha list]', 'route:Zeta'],
            $this->describe($menu->encounterDataSection()),
        );
    }

    public function testEntriesWithoutAccessAndSubmenusWithoutVisibleLinksAreLeftOut(): void
    {
        $menu = $this->menu([
            $this->item('encounters', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Encounters', 'r_encounters', granted: 'ROLE_ADMIN'),
            $this->item('secret', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Secret', 'r_secret', granted: 'ROLE_OTHER'),
            $this->item('empty', Menu::ADMIN_GROUP_ENCOUNTER_DATA, 'Empty'),
            $this->item('empty-child', 'empty', 'Hidden', 'r_hidden', granted: 'ROLE_OTHER'),
        ], granted: ['ROLE_ADMIN']);

        self::assertSame(['section', 'route:Encounters'], $this->describe($menu->encounterDataSection()));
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
     * @param list<RouteMenuItem|SectionMenuItem|SubMenuItem> $items
     *
     * @return list<string>
     */
    private function describe(array $items): array
    {
        return array_map(function (RouteMenuItem|SectionMenuItem|SubMenuItem $item): string {
            $dto = $item->getAsDto();

            return match ($dto->getType()) {
                MenuItemDto::TYPE_SECTION => 'section',
                MenuItemDto::TYPE_SUBMENU => 'submenu:'.$this->label($dto).'['.implode(',', array_map($this->label(...), $dto->getSubItems())).']',
                default => 'route:'.$this->label($dto),
            };
        }, $items);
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
    private function menu(array $items, ?array $granted = null): ContributedAdminMenu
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

        return new ContributedAdminMenu(new NavigationBuilder([new AdminNavigationProvider(), $provider], $authorizationChecker, $this->translator()));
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
