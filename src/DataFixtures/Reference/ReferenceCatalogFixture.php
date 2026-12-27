<?php

declare(strict_types=1);

namespace App\DataFixtures\Reference;

use App\Allocation\Application\ReferenceCatalog\Import\ReferenceCatalogImportApplier;
use App\Allocation\Application\ReferenceCatalog\Import\ReferenceCatalogImportPlanner;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogPackage;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogPackageReader;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogPackageWriter;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogViolation;
use App\Allocation\Application\ReferenceCatalog\ReferenceCatalogType;
use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\DistrictGeometry;
use App\Allocation\Domain\Entity\InfectionAlias;
use App\Allocation\Domain\Entity\OccasionAlias;
use App\Allocation\Domain\Entity\SpecialityAlias;
use App\DataFixtures\UserFixtures;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Loads the synthetic reference catalog through the same validation and import as a real package (ADR 020).
 *
 * With `FIXTURES_REFERENCE_PACKAGE` the catalog of that package replaces the synthetic one, except
 * states, dispatch areas and hospitals, which stay synthetic (`ComposedReferenceCatalog`).
 * The districts get their coarse demo shapes in the database, without a network call (ADR 041).
 *
 * The synthetic rows are not audited (#2229): about 700 `create` entries for generated master data say nothing and
 * cost about a third of the load time. A reference catalog imported in the administration is audited as before.
 */
final class ReferenceCatalogFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    public function __construct(
        private readonly SyntheticReferenceCatalogBuilder $builder,
        private readonly ReferenceCatalogPackageWriter $writer,
        private readonly ReferenceCatalogPackageReader $reader,
        private readonly ReferenceCatalogImportPlanner $planner,
        private readonly ReferenceCatalogImportApplier $applier,
        private readonly ComposedReferenceCatalog $composer,
        private readonly DemoDistrictGeometries $geometries,
        private readonly AuditContext $auditContext,
        #[Autowire(param: 'fixtures.reference_package')]
        private readonly string $referencePackage = '',
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir = '',
    ) {
    }

    #[\Override]
    public function load(ObjectManager $manager): void
    {
        $result = $this->reader->readJson($this->writer->encode($this->catalog()));
        if (!$result->isValid()) {
            throw new \RuntimeException('The reference catalog to load is invalid: '.$this->describe($result->violations));
        }

        $plan = $this->planner->plan($result->package);
        if ($plan->hasConflicts()) {
            throw new \RuntimeException('The reference catalog to load conflicts with the database: '.$this->describe($plan->conflicts));
        }

        $this->auditContext->pushSuppressedEntityAudit($this->catalogEntityClasses());
        try {
            $this->applier->apply($plan, $this->getReference('admin', User::class));
            $this->geometries->store();
        } finally {
            $this->auditContext->popSuppressedEntityAudit();
        }
    }

    /**
     * @return list<class-string>
     */
    private function catalogEntityClasses(): array
    {
        return [
            ...array_map(static fn (ReferenceCatalogType $type): string => $type->entityClass(), ReferenceCatalogType::cases()),
            DepartmentAlias::class,
            SpecialityAlias::class,
            AssignmentAlias::class,
            OccasionAlias::class,
            InfectionAlias::class,
            DistrictGeometry::class,
        ];
    }

    private function catalog(): ReferenceCatalogPackage
    {
        $synthetic = $this->builder->build();
        $path = trim($this->referencePackage);
        if ('' === $path) {
            return $synthetic;
        }
        if (!str_starts_with($path, '/')) {
            $path = rtrim($this->projectDir, '/').'/'.$path;
        }

        $result = $this->reader->read($path);
        if (!$result->isValid()) {
            throw new \RuntimeException(sprintf('The reference package "%s" is invalid: %s', $path, $this->describe($result->violations)));
        }

        return $this->composer->compose($synthetic, $result->package);
    }

    /**
     * @return list<class-string<Fixture>>
     */
    #[\Override]
    public function getDependencies(): array
    {
        return [UserFixtures::class];
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public static function getGroups(): array
    {
        return ['reference', 'dev', 'statistics'];
    }

    /**
     * @param list<ReferenceCatalogViolation> $violations
     */
    private function describe(array $violations): string
    {
        return implode('; ', array_map(
            static fn (ReferenceCatalogViolation $violation): string => $violation->path.': '.$violation->message,
            \array_slice($violations, 0, 5),
        ));
    }
}
