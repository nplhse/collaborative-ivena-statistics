<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\TestBundle;

use App\Allocation\Application\Explore\Catalog\CatalogGlossaryEntryRegistry;
use App\Allocation\Application\Explore\DataCatalog\DataCatalog;
use App\Allocation\Application\Explore\Overview\ExploreEntryRegistry;
use App\Allocation\Application\Hospital\MyHospitals\Action\MyHospitalActionRegistry;
use App\Shared\Application\DataTable\DataTablePreferenceDefinitionRegistry;
use App\Shared\Application\Navigation\Tool\ToolRegistry;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDataCatalog;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayGlossaryEntries;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayHospitalActions;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayListColumns;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayOverviewEntries;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTools;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayUiAccess;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The UI hooks of the plugin API (#2891, ADR 057) reach the core from a plugin bundle: the test bundle contributes
 * one entry to each registry, shown to the role of the test bundle only.
 */
final class TestBundleUiHooksTest extends DatabaseKernelTestCase
{
    public function testEveryUiHookOfTheTestBundleReachesItsRegistry(): void
    {
        self::bootKernel();
        $this->signInWith([InpatientStayUiAccess::ROLE, 'ROLE_PARTICIPANT']);
        $container = self::getContainer();

        $tools = array_map(static fn ($tool): string => $tool->key, $container->get(ToolRegistry::class)->availableTools());
        self::assertContains(InpatientStayTools::KEY, $tools);

        $explore = [];
        foreach ($container->get(ExploreEntryRegistry::class)->byGroup() as $entries) {
            foreach ($entries as $entry) {
                $explore[] = $entry->key;
            }
        }
        self::assertContains(InpatientStayOverviewEntries::KEY, $explore);

        $glossary = array_map(static fn ($entry): string => $entry->key, $container->get(CatalogGlossaryEntryRegistry::class)->entries());
        self::assertContains(InpatientStayGlossaryEntries::KEY, $glossary);

        $objects = [];
        foreach ($container->get(DataCatalog::class)->visibleObjects() as $object) {
            $objects[$object->key] = $object;
        }
        self::assertArrayHasKey(InpatientStayDataCatalog::KEY, $objects);
        self::assertSame('test_inpatient_stay', $objects[InpatientStayDataCatalog::KEY]->table, 'resolved from the Doctrine mapping');

        $actions = $container->get(MyHospitalActionRegistry::class)->actionsFor([7]);
        self::assertSame([InpatientStayHospitalActions::KEY], array_map(static fn ($action): string => $action->key, $actions[7] ?? []));

        self::assertNotNull($container->get(DataTablePreferenceDefinitionRegistry::class)->get(InpatientStayListColumns::PREFERENCE_KEY));
    }

    public function testWithoutTheRoleTheEntriesStayHidden(): void
    {
        self::bootKernel();
        $this->signInWith(['ROLE_ADMIN']);
        $container = self::getContainer();

        $tools = array_map(static fn ($tool): string => $tool->key, $container->get(ToolRegistry::class)->availableTools());
        self::assertNotContains(InpatientStayTools::KEY, $tools);
        $actions = array_map(static fn ($action): string => $action->key, $container->get(MyHospitalActionRegistry::class)->actionsFor([7])[7] ?? []);
        self::assertNotContains(InpatientStayHospitalActions::KEY, $actions);
        $objects = array_map(static fn ($object): string => $object->key, $container->get(DataCatalog::class)->visibleObjects());
        self::assertNotContains(InpatientStayDataCatalog::KEY, $objects);
    }

    /**
     * @param list<string> $roles
     */
    private function signInWith(array $roles): void
    {
        $user = new InMemoryUser('test-bundle', null, $roles);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $roles));
    }
}
