<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\TestBundle;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Encounter\Application\Contract\DepartmentCatalogInterface;
use App\Encounter\Application\Display\EncounterListColumnRegistry;
use App\Encounter\Application\Event\EncountersImported;
use App\Encounter\Contract\Assignment\EncounterHospitalLockInterface;
use App\Encounter\Contract\Display\RecordSectionReaderInterface;
use App\Encounter\Infrastructure\Query\EncounterKeyChangeSummaryQuery;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Service\ImportPreviousRunCleanupService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Import\UI\Http\Presenter\ImportDetailViewFactory;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayCoreServices;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayEncounterListColumn;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayHookCalls;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayImportSection;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayUiAccess;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The import and encounter hooks of the plugin API (#2891, ADR 057) reach the core from a plugin bundle. The hook
 * contracts themselves are covered by the tests of their consumers with stubs; here the test bundle is the plugin.
 * The course in the case file is covered by SchemaContributionsControllerTest.
 */
final class TestBundleImportEncounterHooksTest extends DatabaseKernelTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        InpatientStayHookCalls::reset();
    }

    public function testARerunCallsTheRerunParticipantBeforeTheDataRemover(): void
    {
        $import = $this->import();

        self::getContainer()->get(ImportPreviousRunCleanupService::class)->cleanup($import);

        $id = (int) $import->getId();
        self::assertSame(['rerun:'.$id, 'remove:'.$id], $this->calls());
    }

    public function testTheImportDetailShowsTheSectionOfThePlugin(): void
    {
        $import = $this->import();
        $factory = self::getContainer()->get(ImportDetailViewFactory::class);

        self::assertSame([], $factory->create($import)->sections, 'hidden without the role');

        $this->signInWithTheTestRole();
        $sections = $factory->create($import)->sections;
        self::assertCount(1, $sections);
        self::assertSame(InpatientStayImportSection::TEMPLATE, $sections[0]->template);
    }

    public function testThePluginListensToTheImportEvents(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);

        $dispatcher->dispatch(new ImportCompleted(41));
        $dispatcher->dispatch(new EncountersImported(7, 42, ['2026-12-01']));

        self::assertContains('import_completed:41', $this->calls());
        self::assertContains('encounters_imported:42', $this->calls());
    }

    public function testTheEncounterListOffersTheColumnOfThePlugin(): void
    {
        $this->signInWithTheTestRole();
        $registry = self::getContainer()->get(EncounterListColumnRegistry::class);

        self::assertContains(InpatientStayEncounterListColumn::KEY, array_map(static fn ($column): string => $column->key, $registry->columns()));
        self::assertArrayHasKey(5, $registry->cells([5], [InpatientStayEncounterListColumn::KEY])[InpatientStayEncounterListColumn::KEY] ?? []);
    }

    public function testTheKeyChangeAddsTheFiguresOfThePlugin(): void
    {
        $hospitalId = (int) $this->import()->getHospital()?->getId();
        $query = self::getContainer()->get(EncounterKeyChangeSummaryQuery::class);
        $without = $query->forHospital($hospitalId);

        $this->signInWithTheTestRole();
        $with = $query->forHospital($hospitalId);

        self::assertSame(2, $with['links'] - $without['links']);
        self::assertSame(1, $with['decisions'] - $without['decisions']);
    }

    public function testThePluginUsesTheCoreServicesOfTheEncounterContract(): void
    {
        $hospitalId = (int) $this->import()->getHospital()?->getId();
        $services = new InpatientStayCoreServices(self::getContainer()->get(RecordSectionReaderInterface::class), self::getContainer()->get(EncounterHospitalLockInterface::class), self::getContainer()->get(DepartmentCatalogInterface::class));

        self::assertSame([], $services->sectionsOf(999_999, $hospitalId), 'an encounter without records has no section');
        self::assertNull($services->departmentId('Raumfahrtmedizin'), 'a name outside the catalog has no department');

        $connection = self::getContainer()->get(Connection::class);
        $connection->beginTransaction();
        $services->lockHospital($hospitalId);
        $connection->rollBack();

        $this->expectException(\LogicException::class);
        $services->lockHospital($hospitalId);
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        return InpatientStayHookCalls::calls();
    }

    private function import(): Import
    {
        UserFactory::createOne();
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'type' => ImportType::ALLOCATION, 'status' => ImportStatus::COMPLETED, 'runCount' => 1]);

        $stored = self::getContainer()->get(ImportRepository::class)->find((int) $import->getId());
        self::assertInstanceOf(Import::class, $stored);

        return $stored;
    }

    private function signInWithTheTestRole(): void
    {
        $roles = [InpatientStayUiAccess::ROLE, 'ROLE_ADMIN'];
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken(new InMemoryUser('test-bundle', null, $roles), 'main', $roles));
    }
}
