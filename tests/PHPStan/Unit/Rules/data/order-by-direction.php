<?php

declare(strict_types=1);

use Doctrine\ORM\QueryBuilder;

function orderByDirection(QueryBuilder $qb, string $direction, \SortDirection $enum): void
{
    $qb->orderBy('a.id', 'ASC');
    $qb->addOrderBy('a.name', 'DESC');
    $qb->orderBy('a.id', $direction);
    $qb->orderBy(sort: 'a.id', order: 'asc');
    $qb->orderBy('a.id', \SortDirection::Ascending);
    $qb->addOrderBy('a.name', $enum);
    $qb->orderBy('a.id');
    $qb->addOrderBy(new Doctrine\ORM\Query\Expr\OrderBy());
}

final class NotAQueryBuilder
{
    public function orderBy(string $sort, string $order): self
    {
        return $this;
    }
}

function otherOrderBy(NotAQueryBuilder $other): void
{
    $other->orderBy('a.id', 'ASC');
}
