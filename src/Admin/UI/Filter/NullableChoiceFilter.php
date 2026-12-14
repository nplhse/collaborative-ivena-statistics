<?php

declare(strict_types=1);

namespace App\Admin\UI\Filter;

use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Filter\FilterInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FieldDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FilterDataDto;
use EasyCorp\Bundle\EasyAdminBundle\Filter\FilterTrait;
use EasyCorp\Bundle\EasyAdminBundle\Form\Filter\Type\ChoiceFilterType;
use EasyCorp\Bundle\EasyAdminBundle\Form\Type\ComparisonType;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Choice filter on a nullable column whose choices include "no value": the choice `NONE` matches NULL, the others
 * the stored value. EasyAdmin's ChoiceFilter cannot select NULL next to other values.
 */
final class NullableChoiceFilter implements FilterInterface
{
    use FilterTrait;

    public const string NONE = '__none__';

    /**
     * @param array<string, TranslatableInterface|string> $choices stored value => label; add `NONE` for NULL
     */
    public static function new(string $propertyName, TranslatableInterface|string $label, array $choices): self
    {
        return new self()
            ->setFilterFqcn(self::class)
            ->setProperty($propertyName)
            ->setLabel($label)
            ->setFormType(ChoiceFilterType::class)
            ->setFormTypeOption('translation_domain', 'EasyAdminBundle')
            ->setFormTypeOption('value_type_options.multiple', true)
            ->setFormTypeOption('value_type_options.choices', array_keys($choices))
            ->setFormTypeOption('value_type_options.choice_label', static fn (int|string $value): TranslatableInterface|string => $choices[$value] ?? (string) $value);
    }

    #[\Override]
    public function apply(QueryBuilder $queryBuilder, FilterDataDto $filterDataDto, ?FieldDto $fieldDto, EntityDto $entityDto): void
    {
        $value = $filterDataDto->getValue();
        $selected = array_values(array_map(strval(...), \is_array($value) ? $value : (null === $value ? [] : [$value])));
        if ([] === $selected) {
            return;
        }

        $alias = $filterDataDto->getEntityAlias();
        $property = $filterDataDto->getProperty();
        $parameter = $filterDataDto->getParameterName();
        $negate = \in_array($filterDataDto->getComparison(), [ComparisonType::NEQ, 'NOT IN'], true);
        $withNull = \in_array(self::NONE, $selected, true);
        $values = array_values(array_filter($selected, static fn (string $item): bool => self::NONE !== $item));

        $field = \sprintf('%s.%s', $alias, $property);
        if ($negate) {
            // Not one of the values; NULL only stays when "no value" is not among them.
            if ([] !== $values) {
                $queryBuilder->andWhere($withNull
                    ? \sprintf('%s NOT IN (:%s)', $field, $parameter)
                    : \sprintf('(%s NOT IN (:%s) OR %s IS NULL)', $field, $parameter, $field))
                    ->setParameter($parameter, $values);
            }

            if ($withNull) {
                $queryBuilder->andWhere(\sprintf('%s IS NOT NULL', $field));
            }

            return;
        }

        $orX = new Orx();
        if ([] !== $values) {
            $orX->add(\sprintf('%s IN (:%s)', $field, $parameter));
            $queryBuilder->setParameter($parameter, $values);
        }

        if ($withNull) {
            $orX->add(\sprintf('%s IS NULL', $field));
        }

        $queryBuilder->andWhere($orX);
    }
}
