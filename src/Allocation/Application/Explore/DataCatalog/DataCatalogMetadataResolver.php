<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\DataCatalog;

use App\Allocation\Application\DTO\DataCatalog\CatalogCode;
use App\Allocation\Application\DTO\DataCatalog\CatalogGroup;
use App\Allocation\Application\DTO\DataCatalog\CatalogObject;
use App\Allocation\Application\DTO\DataCatalog\CatalogVariable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\FieldMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;

/**
 * Reads table, column, type, nullability, codes and reference targets of documented variables from
 * the Doctrine mapping. Loading class metadata runs no database query. The enum of a code set (a JSON
 * list of codes) is named by the definition, because the mapping cannot provide it. The storage type is
 * the column declaration of the configured platform; with a configured server version this needs no
 * connection either.
 */
final readonly class DataCatalogMetadataResolver
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function resolve(DataObjectDefinition $definition): CatalogObject
    {
        $metadata = $this->entityManager->getClassMetadata($definition->entityClass);

        $groups = array_map(
            fn (VariableGroupDefinition $group): CatalogGroup => new CatalogGroup(
                $group->key,
                array_map(
                    fn (VariableDefinition $variable): CatalogVariable => $this->variable($metadata, $variable, $definition->translationDomain),
                    $group->variables,
                ),
            ),
            $definition->groups,
        );

        return new CatalogObject(
            $definition->key,
            $definition->entityClass,
            $definition->translationDomain,
            $definition->icon,
            $metadata->getTableName(),
            $definition->contributedByPlugin,
            $groups,
        );
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function variable(ClassMetadata $metadata, VariableDefinition $variable, string $domain): CatalogVariable
    {
        $segments = explode('.', $variable->property);
        $nullable = false;

        while (true) {
            $path = implode('.', $segments);
            if ($metadata->hasField($path)) {
                $field = $metadata->getFieldMapping($path);
                $enum = $field->enumType;
                $type = DataCatalogType::fromDoctrine($field->type, null !== $enum);

                if (null !== $variable->codeSetEnum) {
                    $enum = $this->codeSetEnum($variable, $field->type);
                    $type = DataCatalogType::CODE_SET;
                }

                return new CatalogVariable(
                    $variable->key,
                    $domain,
                    $type,
                    $nullable || true === $field->nullable,
                    $metadata->getTableName(),
                    $field->columnName,
                    null === $enum ? [] : $this->codes($enum, $variable->codeLabels),
                    $variable->range,
                    storageType: $this->storageType($field),
                    glossary: $variable->glossary,
                );
            }

            $name = array_shift($segments);
            $association = $metadata->hasAssociation($name) ? $metadata->getAssociationMapping($name) : null;
            if (!$association instanceof ToOneOwningSideMapping) {
                throw new \LogicException(sprintf('Data catalog variable "%s": "%s" is no mapped field or owning to-one association of %s.', $variable->key, $name, $metadata->getName()));
            }

            $joinColumn = $association->joinColumns[0];
            $nullable = $nullable || false !== $joinColumn->nullable;
            $target = $this->entityManager->getClassMetadata($association->targetEntity);

            if ([] === $segments) {
                return new CatalogVariable(
                    $variable->key,
                    $domain,
                    DataCatalogType::REFERENCE,
                    $nullable,
                    $metadata->getTableName(),
                    $joinColumn->name,
                    referenceClass: $association->targetEntity,
                    referenceTable: $target->getTableName(),
                    storageType: $this->referenceStorageType($target, $joinColumn->referencedColumnName),
                );
            }

            $metadata = $target;
        }
    }

    private function storageType(FieldMapping $field): string
    {
        // Mappings that still use the deprecated jsonb platform option (the ED visit plugin) are named directly.
        if (Types::JSON === $field->type && true === ($field->options['jsonb'] ?? false)) {
            return 'jsonb';
        }

        $length = $field->length;
        if (null === $length && Types::STRING === $field->type) {
            // Same default as the schema tool, so the declaration matches the created column.
            $length = $this->entityManager->getConfiguration()->getDefaultStringTypeSchemaLength();
        }

        $column = array_filter([
            'length' => $length,
            'precision' => $field->precision,
            'scale' => $field->scale,
        ], static fn (?int $value): bool => null !== $value);

        $connection = $this->entityManager->getConnection();
        $type = $connection->getConfiguration()->getTypeProvider()->get($field->type);

        return strtolower($type->getSQLDeclaration($column, $connection->getDatabasePlatform()));
    }

    /**
     * @param ClassMetadata<object> $target
     */
    private function referenceStorageType(ClassMetadata $target, string $referencedColumn): ?string
    {
        $field = $target->getFieldForColumn($referencedColumn);

        return $target->hasField($field) ? $this->storageType($target->getFieldMapping($field)) : null;
    }

    /**
     * @return class-string<\BackedEnum>
     */
    private function codeSetEnum(VariableDefinition $variable, string $columnType): string
    {
        $enum = (string) $variable->codeSetEnum;
        if (!is_a($enum, \BackedEnum::class, true)) {
            throw new \LogicException(sprintf('Data catalog variable "%s": code set enum "%s" is no backed enum.', $variable->key, $enum));
        }

        if (!\in_array($columnType, [Types::JSON, Types::JSONB], true)) {
            throw new \LogicException(sprintf('Data catalog variable "%s": a code set needs a JSON column, "%s" is mapped as %s.', $variable->key, $variable->property, $columnType));
        }

        return $enum;
    }

    /**
     * @param class-string<\BackedEnum> $enum
     *
     * @return list<CatalogCode>
     */
    private function codes(string $enum, ?CodeLabels $labels): array
    {
        return array_map(
            static function (\BackedEnum $case) use ($labels): CatalogCode {
                $code = (string) $case->value;
                if (!$labels instanceof CodeLabels) {
                    return new CatalogCode($code, null, null);
                }

                if (null !== $labels->prefix) {
                    return new CatalogCode($code, $labels->prefix.$code.$labels->suffix, $labels->domain);
                }

                if (!method_exists($case, 'label')) {
                    throw new \LogicException(sprintf('%s has no label() method.', $case::class));
                }

                return new CatalogCode($code, (string) $case->label(), $labels->domain);
            },
            $enum::cases(),
        );
    }
}
