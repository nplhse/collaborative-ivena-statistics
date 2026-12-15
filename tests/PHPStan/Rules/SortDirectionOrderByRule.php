<?php

declare(strict_types=1);

namespace App\Tests\PHPStan\Rules;

use Doctrine\ORM\QueryBuilder;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\VerbosityLevel;

/**
 * Reports QueryBuilder::orderBy() and addOrderBy() calls whose direction is not a \SortDirection.
 * Doctrine ORM 3.8 deprecates strings such as 'ASC' there (doctrine/orm#11313), and the tests do
 * not see that deprecation because it is raised inside vendor code (#1738).
 *
 * @implements Rule<MethodCall>
 */
final readonly class SortDirectionOrderByRule implements Rule
{
    public const string IDENTIFIER = 'app.orderByDirection';

    private const array METHODS = ['orderby', 'addorderby'];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || $node->isFirstClassCallable()) {
            return [];
        }

        $method = $node->name->toLowerString();
        if (!\in_array($method, self::METHODS, true)) {
            return [];
        }

        if (!new ObjectType(QueryBuilder::class)->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }

        $direction = $this->directionArgument($node->getArgs());
        if (!$direction instanceof Arg) {
            return [];
        }

        if (new ObjectType(\SortDirection::class)->isSuperTypeOf($scope->getType($direction->value))->yes()) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf(
            'Pass a \SortDirection as direction to QueryBuilder::%s(), not %s; strings are deprecated in Doctrine ORM 3.8.',
            'orderby' === $method ? 'orderBy' : 'addOrderBy',
            $scope->getType($direction->value)->describe(VerbosityLevel::typeOnly()),
        ))
            ->identifier(self::IDENTIFIER)
            ->tip('Use \SortDirection::Ascending or \SortDirection::Descending; map request values with App\Shared\Infrastructure\Doctrine\SortDirections::fromString().')
            ->build()];
    }

    /**
     * @param list<Arg> $args
     */
    private function directionArgument(array $args): ?Arg
    {
        foreach ($args as $arg) {
            if ('order' === $arg->name?->toString()) {
                return $arg;
            }
        }

        return isset($args[1]) && null === $args[1]->name ? $args[1] : null;
    }
}
