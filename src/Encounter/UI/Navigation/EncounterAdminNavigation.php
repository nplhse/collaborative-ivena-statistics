<?php

declare(strict_types=1);

namespace App\Encounter\UI\Navigation;

use App\Encounter\UI\Http\Controller\Admin\EncounterCrudController;
use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavigationProviderInterface;
use App\Shared\Application\Navigation\Menu\NavItem;
use App\User\Domain\Security\UserRole;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The encounter list as the first entry of the back office section "Encounter data" (#2698); the entries of
 * schema plugins follow in alphabetical order.
 *
 * @psalm-suppress UnusedClass Tagged via NavigationProviderInterface.
 */
final readonly class EncounterAdminNavigation implements NavigationProviderInterface
{
    #[\Override]
    public function groups(Menu $menu): array
    {
        return [];
    }

    #[\Override]
    public function items(Menu $menu): array
    {
        if (Menu::Admin !== $menu) {
            return [];
        }

        return [
            new NavItem(
                id: 'encounters',
                parentId: Menu::ADMIN_GROUP_ENCOUNTER_DATA,
                label: new TranslatableMessage('encounter.admin.list.entity.plural', [], 'encounter'),
                route: EncounterCrudController::INDEX_ROUTE,
                icon: 'fas fa-notes-medical',
                grantedAttribute: UserRole::ADMIN,
                weight: -100,
            ),
        ];
    }
}
