<?php

declare(strict_types=1);

namespace App\User\Infrastructure\PersonalData;

use App\Shared\Application\Plugin\PluginObligationCheckInterface;
use App\User\Application\PersonalData\PersonalDataReferences;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;

/**
 * Every column that refers to a user account is listed as a personal data reference, by the core catalog or by the
 * plugin that owns the table (#2893), so that the personal data overview and the account removal find it. Only
 * tables of mapped entities count: the tables of a removed plugin stay in the database without code, and the core
 * table list of #2888 covers them.
 */
final readonly class PersonalDataReferenceCheck implements PluginObligationCheckInterface
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private PersonalDataReferences $references,
    ) {
    }

    #[\Override]
    public function problems(): array
    {
        /** @var list<string> $foreignKeys */
        $foreignKeys = $this->connection->fetchFirstColumn(
            "SELECT DISTINCT t.relname || '.' || a.attname
             FROM pg_constraint c
             JOIN pg_class t ON t.oid = c.conrelid
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
             WHERE c.contype = 'f' AND c.confrelid = '\"user\"'::regclass
             ORDER BY 1",
        );

        return self::unlisted($foreignKeys, $this->mappedTables(), array_keys($this->references->all()));
    }

    /**
     * @param list<string> $foreignKeys  `table.column` of every foreign key to the account
     * @param list<string> $mappedTables tables of mapped entities and their join tables
     * @param list<string> $listed       `table.column` of every personal data reference
     *
     * @return list<string>
     */
    public static function unlisted(array $foreignKeys, array $mappedTables, array $listed): array
    {
        $problems = [];
        foreach ($foreignKeys as $reference) {
            if (\in_array(strstr($reference, '.', true), $mappedTables, true) && !\in_array($reference, $listed, true)) {
                $problems[] = \sprintf('The column %s refers to user accounts, but no personal data reference lists it.', $reference);
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function mappedTables(): array
    {
        $tables = [];
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            $tables[] = $metadata->getTableName();
            foreach ($metadata->getAssociationMappings() as $association) {
                if ($association instanceof ManyToManyOwningSideMapping) {
                    $tables[] = $association->joinTable->name;
                }
            }
        }

        return array_values(array_unique($tables));
    }
}
