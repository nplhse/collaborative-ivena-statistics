<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Application\ExplorerSystemViewSeeder;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class SavedExplorerViewRepositoryTest extends KernelTestCase
{
    private SavedExplorerViewRepository $repository;

    private ExplorerSystemViewSeeder $seeder;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->repository = $container->get(SavedExplorerViewRepository::class);
        $this->seeder = $container->get(ExplorerSystemViewSeeder::class);

        UserFactory::createOne([
            'username' => 'admin',
            'roles' => ['ROLE_USER', 'ROLE_ADMIN'],
        ]);
    }

    public function testSaveAndFindBySlug(): void
    {
        $admin = UserFactory::find(['username' => 'admin']);
        $view = new SavedExplorerView(
            slug: 'test-view',
            title: 'Test view',
            category: 'Allocations',
            configJson: ['schemaVersion' => 1],
            description: 'Test description',
            isSystem: true,
        );
        $view->setCreatedBy($admin);
        $this->repository->save($view);

        $found = $this->repository->findBySlug('test-view');
        self::assertInstanceOf(SavedExplorerView::class, $found);
        self::assertSame('Test view', $found->getTitle());
        self::assertTrue($found->isSystem());
        self::assertTrue($found->wasCreatedBy($admin));
    }

    public function testFindByCreatorOrderedReturnsOnlyUserViewsForCreator(): void
    {
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $other = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        $ownView = new SavedExplorerView(
            slug: null,
            title: 'My custom view',
            category: 'My views',
            configJson: ['schemaVersion' => 1],
            isSystem: false,
        );
        $ownView->setCreatedBy($creator);
        $this->repository->save($ownView);

        $foreignView = new SavedExplorerView(
            slug: null,
            title: 'Foreign view',
            category: 'My views',
            configJson: ['schemaVersion' => 1],
            isSystem: false,
        );
        $foreignView->setCreatedBy($other);
        $this->repository->save($foreignView);

        $results = $this->repository->findByCreatorOrdered($creator);
        self::assertCount(1, $results);
        self::assertSame('My custom view', $results[0]->getTitle());
    }

    public function testSeederIsIdempotent(): void
    {
        $first = $this->seeder->sync();
        $second = $this->seeder->sync();

        self::assertSame(44, $first->created);
        self::assertSame(0, $first->updated);
        self::assertSame(0, $second->created);
        self::assertSame(0, $second->updated);
        self::assertSame(44, $second->skipped);

        $views = $this->repository->findAllSystemViewsOrdered();
        self::assertCount(44, $views);
        $admin = UserFactory::find(['username' => 'admin']);
        foreach ($views as $view) {
            self::assertTrue($view->wasCreatedBy($admin));
        }
        $slugs = array_map(static fn (SavedExplorerView $view): ?string => $view->getSlug(), $views);
        self::assertContains('allocations-over-time', $slugs);
        self::assertContains('urgency-over-time', $slugs);
        self::assertContains('allocations-weekday-by-day-time-heatmap', $slugs);
        self::assertContains('beds-distribution-by-location', $slugs);
    }

    /**
     * The first administrator is disabled after the first sync, so 'successor' takes over. Expected: the existing view
     * counts as up to date and keeps its creator; a new view belongs to 'successor'.
     */
    public function testAnotherFirstAdministratorDoesNotChangeExistingViews(): void
    {
        $this->seeder->sync(['allocations-over-time']);
        $first = UserFactory::find(['username' => 'admin']);
        $successor = UserFactory::new()->asAdmin()->create(['username' => 'successor']);
        $first->setIsEnabled(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $result = $this->seeder->sync(['allocations-over-time', 'gender-distribution']);

        self::assertSame([1, 0, 1], [$result->created, $result->updated, $result->skipped]);
        self::assertTrue($this->repository->findBySlug('allocations-over-time')?->wasCreatedBy($first));
        self::assertTrue($this->repository->findBySlug('gender-distribution')?->wasCreatedBy($successor));
    }

    /**
     * With slugs the seeder syncs only those views; a second call with another slug adds it next to the first.
     */
    public function testSeederSyncsOnlyTheNamedViews(): void
    {
        $first = $this->seeder->sync(['allocations-over-time', 'hospitals-by-tier']);
        $second = $this->seeder->sync(['allocations-over-time', 'gender-distribution']);

        self::assertSame(2, $first->created);
        self::assertSame(1, $second->created);
        self::assertSame(1, $second->skipped);
        $slugs = array_map(static fn (SavedExplorerView $view): ?string => $view->getSlug(), $this->repository->findAllSystemViewsOrdered());
        self::assertEqualsCanonicalizing(['allocations-over-time', 'hospitals-by-tier', 'gender-distribution'], $slugs);
    }

    public function testSeederRejectsAnUnknownSlugBeforeWriting(): void
    {
        try {
            $this->seeder->sync(['allocations-over-time', 'no-such-view']);
            self::fail('An unknown slug must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Unknown explorer system view(s): no-such-view.', $exception->getMessage());
        }

        self::assertSame([], $this->repository->findAllSystemViewsOrdered());
    }
}
