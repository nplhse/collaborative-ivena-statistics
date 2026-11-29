<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Application;

use App\Shared\Application\DataTable\DataTablePreferenceSchema;
use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Shared\Domain\Entity\DataTablePreference;
use App\Shared\Infrastructure\Repository\DataTablePreferenceRepository;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureEventTableColumns;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureUnitTableColumns;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class DataTablePreferenceServiceTest extends KernelTestCase
{
    use Factories;

    /** Input the service reconciles with the definition: an unknown column in the order. */
    private const array UNRECONCILED_INPUT = [
        'visibleColumns' => ['reasons'],
        'columnOrder' => ['reasons', 'unknown', 'startsAt'],
        'pageSize' => 50,
    ];

    public function testTheFirstUserGetsTheirOwnPreferences(): void
    {
        [$first, , $schema] = $this->preferencesOfTwoUsersAndTwoTables();

        $state = $this->service()->resolve($first, $schema);

        self::assertSame(50, $state->pageSize);
        self::assertSame('reasons', $state->columnOrder[0]);
    }

    public function testTheSecondUserGetsTheirOwnPreferences(): void
    {
        [, $second, $schema] = $this->preferencesOfTwoUsersAndTwoTables();

        $state = $this->service()->resolve($second, $schema);

        self::assertSame(100, $state->pageSize);
        self::assertSame('hospital', $state->columnOrder[0]);
    }

    public function testAnotherTableOfTheSameUserHasItsOwnPreferences(): void
    {
        [$first, , , $otherSchema] = $this->preferencesOfTwoUsersAndTwoTables();

        $state = $this->service()->resolve($first, $otherSchema);

        self::assertSame(['beta', 'alpha'], $state->columnOrder);
    }

    public function testStoredPreferencesAreReconciledWithAnEvolvedDefinition(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-evolution']);
        $repository = self::getContainer()->get(DataTablePreferenceRepository::class);
        $service = self::getContainer()->get(DataTablePreferenceService::class);
        $schema = new DataTablePreferenceSchema(
            'test.evolved_table',
            ['required', 'known', 'new'],
            ['required', 'new'],
            ['required'],
        );
        $repository->save(new DataTablePreference($user, $schema->key, [
            'visibleColumns' => ['removed', 'known'],
            'columnOrder' => ['removed', 'known', 'required'],
            'pageSize' => 999,
        ]));

        $state = $service->resolve($user, $schema);

        self::assertSame(['known', 'required', 'new'], $state->columnOrder);
        self::assertSame(['known', 'new', 'required'], $state->visibleColumns);
        self::assertSame(25, $state->pageSize);
    }

    public function testSaveStoresThePreferenceOfTheRegisteredDefinition(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-save']);
        $schema = $this->closureEventSchema();

        $this->service()->save($user, $schema->key, self::UNRECONCILED_INPUT);

        self::assertNotNull(self::getContainer()->get(DataTablePreferenceRepository::class)->findForUserAndTable($user, $schema->key));
    }

    public function testASavedPreferenceIsReconciledWithTheRegisteredDefinition(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-saved']);
        $schema = $this->closureEventSchema();
        $this->service()->save($user, $schema->key, self::UNRECONCILED_INPUT);

        $saved = $this->service()->resolve($user, $schema);

        self::assertSame('reasons', $saved->columnOrder[0]);
        self::assertContains('startsAt', $saved->visibleColumns);
    }

    public function testResetDeletesTheStoredPreference(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-reset']);
        $schema = $this->closureEventSchema();
        $this->service()->save($user, $schema->key, self::UNRECONCILED_INPUT);

        $this->service()->reset($user, $schema->key);

        self::assertNull(self::getContainer()->get(DataTablePreferenceRepository::class)->findForUserAndTable($user, $schema->key));
    }

    public function testAfterAResetTheDefaultsAreResolved(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-after-reset']);
        $schema = $this->closureEventSchema();
        $this->service()->save($user, $schema->key, self::UNRECONCILED_INPUT);
        $this->service()->reset($user, $schema->key);

        $state = $this->service()->resolve($user, $schema);

        self::assertSame($schema->defaults()->toArray(), $state->toArray());
    }

    public function testResetColumnsRestoresDefaultLayoutAndKeepsPageSize(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-reset-columns']);
        $service = self::getContainer()->get(DataTablePreferenceService::class);
        $schema = self::getContainer()->get(ClosureEventTableColumns::class)->preferenceSchema();

        $service->save($user, $schema->key, [
            'visibleColumns' => ['reasons'],
            'columnOrder' => ['reasons', 'startsAt'],
            'pageSize' => 50,
        ]);
        $service->resetColumns($user, $schema->key);
        $state = $service->resolve($user, $schema);

        self::assertSame($schema->defaults()->columnOrder, $state->columnOrder);
        self::assertSame($schema->defaults()->visibleColumns, $state->visibleColumns);
        self::assertSame(50, $state->pageSize);
    }

    public function testResetSortRestoresDefaultPageSizeAndKeepsColumns(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-reset-sort']);
        $service = self::getContainer()->get(DataTablePreferenceService::class);
        $schema = self::getContainer()->get(ClosureEventTableColumns::class)->preferenceSchema();

        $service->save($user, $schema->key, [
            'visibleColumns' => ['reasons'],
            'columnOrder' => ['reasons', 'startsAt'],
            'pageSize' => 50,
        ]);
        $saved = $service->resolve($user, $schema);

        $service->resetSort($user, $schema->key);
        $state = $service->resolve($user, $schema);

        self::assertSame($saved->columnOrder, $state->columnOrder);
        self::assertSame($saved->visibleColumns, $state->visibleColumns);
        self::assertSame($schema->defaultPageSize, $state->pageSize);
    }

    public function testSavingWithoutASortKeepsTheStoredSort(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['username' => 'table-pref-keep-sort']);
        $service = self::getContainer()->get(DataTablePreferenceService::class);
        $schema = self::getContainer()->get(ClosureUnitTableColumns::class)->preferenceSchema();
        $service->save($user, $schema->key, ['sortBy' => 'name', 'orderBy' => 'asc', 'pageSize' => 50]);

        $service->save($user, $schema->key, ['visibleColumns' => ['name', 'hospital'], 'columnOrder' => ['hospital', 'name'], 'pageSize' => 25]);

        $state = $service->resolve($user, $schema);
        self::assertSame('name', $state->sortBy);
        self::assertSame('asc', $state->orderBy);
        self::assertSame(25, $state->pageSize);
    }

    /**
     * Two users with their own preferences of the closure event table; the first one also of a second table.
     *
     * @return array{User, User, DataTablePreferenceSchema, DataTablePreferenceSchema}
     */
    private function preferencesOfTwoUsersAndTwoTables(): array
    {
        self::bootKernel();
        $first = UserFactory::createOne(['username' => 'table-pref-first']);
        $second = UserFactory::createOne(['username' => 'table-pref-second']);
        $repository = self::getContainer()->get(DataTablePreferenceRepository::class);
        $schema = $this->closureEventSchema();
        $repository->save(new DataTablePreference($first, $schema->key, [
            'visibleColumns' => ['startsAt', 'event', 'actualMinutes', 'reasons'],
            'columnOrder' => ['reasons', 'startsAt', 'event', 'actualMinutes'],
            'pageSize' => 50,
        ]));
        $repository->save(new DataTablePreference($second, $schema->key, [
            'visibleColumns' => ['startsAt', 'event', 'actualMinutes', 'hospital'],
            'columnOrder' => ['hospital', 'event', 'startsAt', 'actualMinutes'],
            'pageSize' => 100,
        ]));
        $otherSchema = new DataTablePreferenceSchema(
            'test.other_table',
            ['alpha', 'beta'],
            ['alpha'],
            ['alpha'],
        );
        $repository->save(new DataTablePreference($first, $otherSchema->key, [
            'visibleColumns' => ['alpha', 'beta'],
            'columnOrder' => ['beta', 'alpha'],
            'pageSize' => 25,
        ]));

        return [$first, $second, $schema, $otherSchema];
    }

    private function closureEventSchema(): DataTablePreferenceSchema
    {
        return self::getContainer()->get(ClosureEventTableColumns::class)->preferenceSchema();
    }

    private function service(): DataTablePreferenceService
    {
        return self::getContainer()->get(DataTablePreferenceService::class);
    }
}
