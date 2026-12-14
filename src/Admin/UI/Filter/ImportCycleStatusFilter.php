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
 * Filter on the computed import cycle status of a hospital (#770, ADR 051), which is not a column: the provider
 * returns hospital id => status key of every assessed hospital. `NONE` selects the participating hospitals without an
 * assessment ("no regular cycle" or "no import yet"); non-participating hospitals never match.
 */
final class ImportCycleStatusFilter implements FilterInterface
{
    use FilterTrait;

    public const string NONE = 'none';

    /** @var (\Closure(): array<int, string>)|null */
    private ?\Closure $statusProvider = null;

    private string $participatingProperty = 'isParticipating';

    /**
     * @param array<string, TranslatableInterface|string> $choices        status key => label; add `NONE` for no assessment
     * @param \Closure(): array<int, string>              $statusProvider called only when the filter is applied
     */
    public static function new(string $propertyName, TranslatableInterface|string $label, array $choices, \Closure $statusProvider, string $participatingProperty = 'isParticipating'): self
    {
        $filter = new self()
            ->setFilterFqcn(self::class)
            ->setProperty($propertyName)
            ->setLabel($label)
            ->setFormType(ChoiceFilterType::class)
            ->setFormTypeOption('translation_domain', 'EasyAdminBundle')
            ->setFormTypeOption('value_type_options.multiple', true)
            ->setFormTypeOption('value_type_options.choices', array_keys($choices))
            ->setFormTypeOption('value_type_options.choice_label', static fn (int|string $value): TranslatableInterface|string => $choices[$value] ?? (string) $value);
        $filter->statusProvider = $statusProvider;
        $filter->participatingProperty = $participatingProperty;

        return $filter;
    }

    #[\Override]
    public function apply(QueryBuilder $queryBuilder, FilterDataDto $filterDataDto, ?FieldDto $fieldDto, EntityDto $entityDto): void
    {
        $value = $filterDataDto->getValue();
        $selected = array_values(array_map(strval(...), \is_array($value) ? $value : (null === $value ? [] : [$value])));
        if ([] === $selected || !$this->statusProvider instanceof \Closure) {
            return;
        }

        $statuses = ($this->statusProvider)();
        $alias = $filterDataDto->getEntityAlias();
        $parameter = $filterDataDto->getParameterName();
        $ids = array_keys(array_filter($statuses, static fn (string $status): bool => \in_array($status, $selected, true)));

        $match = new Orx();
        if ([] !== $ids) {
            $match->add(\sprintf('%s.id IN (:%s_ids)', $alias, $parameter));
            $queryBuilder->setParameter($parameter.'_ids', $ids);
        }

        if (\in_array(self::NONE, $selected, true)) {
            $assessed = array_keys($statuses);
            $none = \sprintf('%s.%s = true', $alias, $this->participatingProperty);
            if ([] !== $assessed) {
                $none .= \sprintf(' AND %s.id NOT IN (:%s_assessed)', $alias, $parameter);
                $queryBuilder->setParameter($parameter.'_assessed', $assessed);
            }

            $match->add($none);
        }

        $condition = 0 === $match->count() ? '1 = 0' : (string) $match;
        $negate = \in_array($filterDataDto->getComparison(), [ComparisonType::NEQ, 'NOT IN'], true);
        $queryBuilder->andWhere($negate ? \sprintf('NOT (%s)', $condition) : \sprintf('(%s)', $condition));
    }
}
