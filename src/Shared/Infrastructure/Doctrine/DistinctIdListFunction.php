<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * Aggregate: the distinct values of an id column as a comma-separated string, e.g. the hospitals behind a group.
 *
 * @psalm-suppress UnusedClass Registered as DQL DISTINCT_ID_LIST.
 */
final class DistinctIdListFunction extends FunctionNode
{
    /** @psalm-suppress PropertyNotSetInConstructor Set by parse(). */
    public Node $field;

    #[\Override]
    public function getSql(SqlWalker $sqlWalker): string
    {
        return sprintf("STRING_AGG(DISTINCT CAST(%s AS TEXT), ',')", $this->field->dispatch($sqlWalker));
    }

    #[\Override]
    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->field = $parser->StringPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
