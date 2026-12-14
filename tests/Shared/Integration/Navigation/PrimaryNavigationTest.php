<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Navigation;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Shared\Application\Navigation\Menu\Menu;
use App\Shared\Application\Navigation\Menu\NavigationBuilder;
use App\Shared\Application\Navigation\Menu\NavigationMenu;
use App\Tests\Shared\Support\AssertsUniqueNavigationRoutes;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The primary menu built from the real providers of all contexts (ADR 035, step 3).
 */
#[ResetDatabase]
final class PrimaryNavigationTest extends KernelTestCase
{
    use AssertsUniqueNavigationRoutes;
    use Factories;

    public function testRoutesAndAreaPrefixesOfAllMenusAreUnique(): void
    {
        self::bootKernel();

        self::assertUniqueNavigationRoutes($this->builder());
    }

    public function testAGuestSeesOnlyTheBlog(): void
    {
        self::bootKernel();

        self::assertSame(['blog'], $this->entryIds($this->builder()->build(Menu::Primary)));
    }

    public function testAParticipantSeesTheAreasInTheOrderOfTheHeader(): void
    {
        self::bootKernel();
        $this->signIn(['ROLE_USER', 'ROLE_PARTICIPANT']);

        self::assertSame(
            ['explore', 'statistics', 'import', 'tools', 'blog'],
            $this->entryIds($this->builder()->build(Menu::Primary)),
        );
    }

    /**
     * The export is a tool since #1633: a hospital owner, who may export, gets no Export entry in the header.
     */
    public function testAHospitalOwnerSeesNoExportEntry(): void
    {
        self::bootKernel();
        $owner = $this->signIn(['ROLE_USER', 'ROLE_PARTICIPANT']);
        HospitalFactory::createOne(['owner' => $owner]);

        self::assertSame(['explore', 'statistics', 'import', 'tools', 'blog'], $this->entryIds($this->builder()->build(Menu::Primary)));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function activeEntryCases(): iterable
    {
        yield 'statistics subpage' => ['app_stats_top_lists_show', 'statistics'];
        yield 'statistics dashboard' => ['app_stats_dashboard', 'statistics'];
        yield 'explore subpage' => ['app_explore_hospital_show', 'explore'];
        yield 'import' => ['app_import_index', 'import'];
        yield 'blog' => ['app_blog_index', 'blog'];
        yield 'page outside every area' => ['app_default', null];
    }

    #[DataProvider('activeEntryCases')]
    public function testEveryPageOfAnAreaMarksItsEntry(string $route, ?string $expectedActiveId): void
    {
        self::bootKernel();
        $this->signIn(['ROLE_USER', 'ROLE_PARTICIPANT']);

        $menu = $this->builder()->build(Menu::Primary, $route);

        self::assertSame($expectedActiveId, $menu->activeId());
    }

    private function builder(): NavigationBuilder
    {
        return self::getContainer()->get(NavigationBuilder::class);
    }

    /**
     * @param list<string> $roles
     */
    private function signIn(array $roles): User
    {
        $user = UserFactory::createOne(['username' => 'primary-nav-user', 'roles' => $roles]);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        return $user;
    }

    /**
     * @return list<string>
     */
    private function entryIds(NavigationMenu $menu): array
    {
        $ids = [];
        foreach ($menu->sections as $section) {
            foreach ($section->nodes as $node) {
                $ids[] = $node->item->id;
            }
        }

        return array_values(array_filter($ids, static fn (string $id): bool => !str_starts_with($id, 'page-')));
    }
}
