<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use Doctrine\ORM\EntityManagerInterface;

final class ProjectionFeatureQuery
{
    private ?bool $hasExtendedClinicalFeatureColumns = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function hasExtendedClinicalFeatureColumns(): bool
    {
        if (\is_bool($this->hasExtendedClinicalFeatureColumns)) {
            return $this->hasExtendedClinicalFeatureColumns;
        }

        $rows = $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
SELECT column_name
FROM information_schema.columns
WHERE table_schema = current_schema()
  AND table_name = :tableName
  AND column_name IN (:columnNames)
SQL,
            [
                'tableName' => 'allocation_stats_projection',
                'columnNames' => ['is_shock', 'is_pregnant', 'is_work_accident'],
            ],
            [
                'columnNames' => \Doctrine\DBAL\ArrayParameterType::STRING,
            ]
        );
        $columnSet = array_fill_keys(array_map(static fn (mixed $value): string => (string) $value, $rows), true);
        $this->hasExtendedClinicalFeatureColumns = isset($columnSet['is_shock'], $columnSet['is_pregnant'], $columnSet['is_work_accident']);

        return $this->hasExtendedClinicalFeatureColumns;
    }
}
