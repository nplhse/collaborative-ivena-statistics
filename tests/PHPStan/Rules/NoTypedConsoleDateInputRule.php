<?php

declare(strict_types=1);

namespace App\Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\ComplexType;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\UnionType;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;

/**
 * Reports console options and arguments typed as a date (`#[Option] ?\DateTimeImmutable $date`, also in a
 * `#[MapInput]` class). Symfony resolves them against the app clock only inside the framework's Application; a
 * command run without it, as every CommandTester test does, reads relative values such as "yesterday" from the
 * system time and ignores mockTime() (#2191).
 *
 * @implements Rule<Node>
 */
final readonly class NoTypedConsoleDateInputRule implements Rule
{
    public const string IDENTIFIER = 'wallClock.consoleDateInput';

    private const array ATTRIBUTES = [Option::class, Argument::class];

    public function __construct(
        private ReflectionProvider $reflectionProvider,
    ) {
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof Param) {
            $type = $node->type;
            $attributeGroups = $node->attrGroups;
            $name = $node->var instanceof Node\Expr\Variable && \is_string($node->var->name) ? $node->var->name : '?';
        } elseif ($node instanceof Property) {
            $type = $node->type;
            $attributeGroups = $node->attrGroups;
            $name = $node->props[0]->name->toString();
        } else {
            return [];
        }

        $attribute = $this->consoleAttribute($attributeGroups);
        if (null === $attribute || !$type instanceof Node || !$this->isDateType($type)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Console %s $%s is typed as a date; outside the framework Application (e.g. in CommandTester tests) Symfony resolves relative values from the system time, not from the Symfony clock.',
                'Option' === $attribute ? 'option' : 'argument',
                $name,
            ))
                ->identifier(self::IDENTIFIER)
                ->tip('Declare it as ?string and parse it with new DatePoint($value, reference: $this->clock->now()) or createFromFormat(\'!Y-m-d\', $value). See docs/03-development/testing.md (Time in code and tests).')
                ->build(),
        ];
    }

    /**
     * @param array<Node\AttributeGroup> $attributeGroups
     *
     * @return 'Option'|'Argument'|null
     */
    private function consoleAttribute(array $attributeGroups): ?string
    {
        foreach ($attributeGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $class = ltrim($attribute->name->toString(), '\\');
                if (\in_array($class, self::ATTRIBUTES, true)) {
                    return Option::class === $class ? 'Option' : 'Argument';
                }
            }
        }

        return null;
    }

    private function isDateType(Identifier|Name|ComplexType $type): bool
    {
        if ($type instanceof NullableType) {
            return $this->isDateType($type->type);
        }

        if ($type instanceof UnionType || $type instanceof IntersectionType) {
            return array_any($type->types, fn (Identifier|Name|IntersectionType $inner): bool => $this->isDateType($inner));
        }

        if (!$type instanceof Name) {
            return false;
        }

        $class = ltrim($type->toString(), '\\');
        if (!$this->reflectionProvider->hasClass($class)) {
            return false;
        }

        return $this->reflectionProvider->getClass($class)->implementsInterface(\DateTimeInterface::class)
            || \DateTimeInterface::class === $class;
    }
}
