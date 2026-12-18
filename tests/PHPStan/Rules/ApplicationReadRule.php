<?php

declare(strict_types=1);

namespace App\Tests\PHPStan\Rules;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Reports reads in the application layer that bypass a repository or query class (ADR 009):
 * getRepository() on an object manager or manager registry, find() on an object manager, and
 * reading methods of a DBAL connection. Writes through the entity manager or the connection stay allowed.
 *
 * @implements Rule<MethodCall>
 */
final readonly class ApplicationReadRule implements Rule
{
    public const string IDENTIFIER_REPOSITORY = 'applicationRead.getRepository';
    public const string IDENTIFIER_FIND = 'applicationRead.find';
    public const string IDENTIFIER_DBAL = 'applicationRead.dbal';

    private const array DBAL_READS = [
        'createquerybuilder', 'executequery',
        'fetchallassociative', 'fetchallassociativeindexed', 'fetchallkeyvalue', 'fetchallnumeric',
        'fetchassociative', 'fetchfirstcolumn', 'fetchnumeric', 'fetchone',
        'iterateassociative', 'iterateassociativeindexed', 'iteratecolumn', 'iteratekeyvalue', 'iteratenumeric',
    ];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || !$this->inApplicationLayer($scope)) {
            return [];
        }

        $method = $node->name->toLowerString();
        $callee = $scope->getType($node->var);

        if ('getrepository' === $method && ($this->is($callee, ObjectManager::class) || $this->is($callee, ManagerRegistry::class))) {
            return [$this->error('getRepository()', self::IDENTIFIER_REPOSITORY)];
        }

        if ('find' === $method && $this->is($callee, ObjectManager::class)) {
            return [$this->error('find() on the entity manager', self::IDENTIFIER_FIND)];
        }

        if (\in_array($method, self::DBAL_READS, true) && $this->is($callee, Connection::class)) {
            return [$this->error(\sprintf('Connection::%s()', $node->name->toString()), self::IDENTIFIER_DBAL)];
        }

        return [];
    }

    private function inApplicationLayer(Scope $scope): bool
    {
        $namespace = $scope->getNamespace() ?? '';

        return 1 === preg_match('/\\\\Application(\\\\|$)/', $namespace)
            && 0 === preg_match('/(^|\\\\)Tests(\\\\|$)/', $namespace);
    }

    /** @param class-string $class */
    private function is(Type $type, string $class): bool
    {
        return new ObjectType($class)->isSuperTypeOf($type)->yes();
    }

    private function error(string $call, string $identifier): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf('Application services must not read through %s (ADR 009).', $call))
            ->identifier($identifier)
            ->tip('Read through a repository or query class in Infrastructure; use a contract in Application where Deptrac forbids the dependency.')
            ->build();
    }
}
