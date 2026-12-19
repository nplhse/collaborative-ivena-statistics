<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Repository;

use Cois\Plugin\EdVisit\Application\Contract\MtsCatalogRepositoryInterface;
use Cois\Plugin\EdVisit\Domain\Entity\MtsAlias;
use Cois\Plugin\EdVisit\Domain\Entity\MtsCatalogItem;
use Cois\Plugin\EdVisit\Domain\Entity\MtsDiagram;
use Cois\Plugin\EdVisit\Domain\Entity\MtsDiagramIndicator;
use Cois\Plugin\EdVisit\Domain\Entity\MtsIndicator;
use Cois\Plugin\EdVisit\Domain\Entity\PlausibilityAreaDiagram;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogSource;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lookups over the MTS catalog entities (diagram, indicator, alias, assignment; ADR 032).
 */
final readonly class MtsCatalogRepository implements MtsCatalogRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function findEntry(MtsCatalogKind $kind, string $code): ?MtsCatalogItem
    {
        return $this->entityManager->getRepository($this->entityClass($kind))->findOneBy(['code' => $code]);
    }

    #[\Override]
    public function findAlias(MtsCatalogKind $kind, string $code): ?MtsAlias
    {
        return $this->entityManager->getRepository(MtsAlias::class)->findOneBy(['kind' => $kind, 'code' => $code]);
    }

    #[\Override]
    public function countAliasesTargeting(MtsCatalogKind $kind, string $code): int
    {
        return $this->entityManager->getRepository(MtsAlias::class)->count(['kind' => $kind, 'targetCode' => $code]);
    }

    #[\Override]
    public function countAssignments(MtsCatalogItem $entry): int
    {
        $field = $entry instanceof MtsDiagram ? 'diagram' : 'indicator';

        return $this->entityManager->getRepository(MtsDiagramIndicator::class)->count([$field => $entry]);
    }

    #[\Override]
    public function countPlausibilityRules(MtsCatalogItem $entry): int
    {
        if (!$entry instanceof MtsDiagram) {
            return 0;
        }

        return $this->entityManager->getRepository(PlausibilityAreaDiagram::class)->count(['diagram' => $entry]);
    }

    #[\Override]
    public function findAssignment(MtsDiagram $diagram, MtsIndicator $indicator): ?MtsDiagramIndicator
    {
        return $this->entityManager->getRepository(MtsDiagramIndicator::class)->findOneBy(['diagram' => $diagram, 'indicator' => $indicator]);
    }

    #[\Override]
    public function activeEntries(MtsCatalogKind $kind): array
    {
        /** @var list<MtsCatalogItem> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($this->entityClass($kind), 'e')
            ->andWhere('e.status <> :merged')
            ->setParameter('merged', MtsCatalogStatus::Merged)
            ->orderBy('e.code', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $entries;
    }

    #[\Override]
    public function insertProvisional(MtsCatalogKind $kind, string $code, \DateTimeImmutable $firstSeenAt, \DateTimeImmutable $createdAt): ?string
    {
        /** @var int|string|false $id */
        $id = $this->entityManager->getConnection()->fetchOne(
            \sprintf('INSERT INTO %s (code, german_name, source, status, first_seen_at, created_at) VALUES (:code, :code, :source, :status, :first_seen_at, :created_at) ON CONFLICT (code) DO NOTHING RETURNING id', MtsCatalogKind::Diagram === $kind ? 'encounter_mts_diagram' : 'encounter_mts_indicator'),
            [
                'code' => $code,
                'source' => MtsCatalogSource::FirstSeen->value,
                'status' => MtsCatalogStatus::Provisional->value,
                'first_seen_at' => $firstSeenAt,
                'created_at' => $createdAt,
            ],
            ['first_seen_at' => Types::DATETIME_IMMUTABLE, 'created_at' => Types::DATETIME_IMMUTABLE],
        );

        return false === $id ? null : (string) $id;
    }

    /**
     * @return class-string<MtsDiagram>|class-string<MtsIndicator>
     */
    private function entityClass(MtsCatalogKind $kind): string
    {
        return MtsCatalogKind::Diagram === $kind ? MtsDiagram::class : MtsIndicator::class;
    }
}
