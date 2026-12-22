<?php

declare(strict_types=1);

namespace App\Tests\Support\Plugin;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Writes the signatures of the plugin API as sorted lines, one per class fact or member, so that a committed snapshot
 * shows every change of the API in a diff (#2883). Only what PHP reflection sees is written: types from PHPDoc and
 * the behaviour of a method are not.
 */
final class PluginApiSignatures
{
    /**
     * Signatures of the classes in the entries; an entry that ends with `\` stands for every class in that namespace
     * below `src/`.
     *
     * @param list<string> $entries
     *
     * @return list<string>
     */
    public static function ofEntries(array $entries, string $sourceRoot): array
    {
        $lines = [];
        foreach (self::classes($entries, $sourceRoot) as $class) {
            array_push($lines, ...self::ofClass($class));
        }

        sort($lines);

        return $lines;
    }

    /**
     * Signatures of Twig components: their name, public properties and `mount()` parameters, the parts a template
     * passes. Other methods serve the component's own template and are left out.
     *
     * @param list<class-string> $classes
     *
     * @return list<string>
     */
    public static function ofComponents(array $classes): array
    {
        $lines = [];
        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getAttributes(AsTwigComponent::class) as $attribute) {
                $lines[] = $class.': '.self::attribute($attribute);
            }
            foreach (self::properties($reflection) as $line) {
                $lines[] = $class.'::'.$line;
            }
            if ($reflection->hasMethod('mount')) {
                $lines[] = $class.'::'.self::method($reflection->getMethod('mount'));
            }
        }

        sort($lines);

        return $lines;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    public static function ofClass(string $class): array
    {
        $reflection = new \ReflectionClass($class);
        $lines = [$class.': '.self::kind($reflection)];

        if (false !== $parent = $reflection->getParentClass()) {
            $lines[] = $class.': extends '.$parent->getName();
        }
        // The interfaces and members every enum has come from PHP, not from the API.
        $interfaces = array_diff($reflection->getInterfaceNames(), [\UnitEnum::class, \BackedEnum::class]);
        sort($interfaces);
        foreach ($interfaces as $interface) {
            $lines[] = $class.': implements '.$interface;
        }
        foreach ($reflection->getAttributes() as $attribute) {
            $lines[] = $class.': '.self::attribute($attribute);
        }

        foreach ($reflection->getReflectionConstants() as $constant) {
            if (!$constant->isPublic()) {
                continue;
            }
            $value = $constant->getValue();
            if (!$constant->isEnumCase() && \is_array($value) && array_is_list($value) && [] !== $value) {
                // One line per item, so that a changed list such as PluginApiSurface::ROUTES shows the changed item.
                foreach ($value as $item) {
                    $lines[] = $class.'::const '.$constant->getName().'[] = '.self::value($item);
                }

                continue;
            }
            $lines[] = $class.($constant->isEnumCase() ? '::case ' : '::const ').$constant->getName().self::caseValue($constant);
        }
        if (!$reflection->isEnum()) {
            foreach (self::properties($reflection) as $line) {
                $lines[] = $class.'::'.$line;
            }
        }
        foreach ($reflection->getMethods() as $method) {
            if (self::visible($reflection, $method) && (!$reflection->isEnum() || !$method->isInternal())) {
                $lines[] = $class.'::'.self::method($method);
            }
        }

        return $lines;
    }

    /**
     * @param list<string> $entries
     *
     * @return list<class-string>
     */
    private static function classes(array $entries, string $sourceRoot): array
    {
        $classes = [];
        foreach ($entries as $entry) {
            if (!str_ends_with($entry, '\\')) {
                $classes[] = $entry;

                continue;
            }
            $folder = $sourceRoot.'/'.str_replace('\\', '/', substr($entry, \strlen('App\\'), -1));
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                    $classes[] = $entry.str_replace('/', '\\', substr($file->getPathname(), \strlen($folder) + 1, -4));
                }
            }
        }

        /** @var list<class-string> $classes */
        $classes = array_values(array_unique($classes));
        sort($classes);

        return $classes;
    }

    /**
     * @param \ReflectionClass<object> $reflection
     */
    private static function kind(\ReflectionClass $reflection): string
    {
        if ($reflection->isEnum()) {
            $backing = new \ReflectionEnum($reflection->getName())->getBackingType();

            return $backing instanceof \ReflectionNamedType ? 'enum: '.$backing : 'enum';
        }
        if ($reflection->isInterface()) {
            return 'interface';
        }
        if ($reflection->isTrait()) {
            return 'trait';
        }

        $modifiers = array_filter([
            $reflection->isFinal() ? 'final' : null,
            $reflection->isAbstract() ? 'abstract' : null,
            $reflection->isReadOnly() ? 'readonly' : null,
        ]);

        return implode(' ', [...$modifiers, 'class']);
    }

    /**
     * Public members, and protected ones of a class a plugin may extend.
     *
     * @param \ReflectionClass<object> $class
     */
    private static function visible(\ReflectionClass $class, \ReflectionMethod|\ReflectionProperty $member): bool
    {
        return $member->isPublic() || ($member->isProtected() && !$class->isFinal());
    }

    /**
     * @param \ReflectionClass<object> $reflection
     *
     * @return list<string>
     */
    private static function properties(\ReflectionClass $reflection): array
    {
        $lines = [];
        foreach ($reflection->getProperties() as $property) {
            if (!self::visible($reflection, $property)) {
                continue;
            }
            $parts = array_filter([
                $property->isProtected() ? 'protected' : 'public',
                $property->isStatic() ? 'static' : null,
                $property->isReadOnly() ? 'readonly' : null,
                null === $property->getType() ? null : (string) $property->getType(),
            ]);
            $default = $property->hasDefaultValue() && !$property->isPromoted() ? ' = '.self::value($property->getDefaultValue()) : '';
            $lines[] = '$'.$property->getName().': '.implode(' ', $parts).$default;
        }

        return $lines;
    }

    private static function method(\ReflectionMethod $method): string
    {
        $modifiers = array_filter([
            $method->isProtected() ? 'protected' : null,
            $method->isStatic() ? 'static' : null,
            $method->isAbstract() && !$method->getDeclaringClass()->isInterface() ? 'abstract' : null,
            $method->isFinal() ? 'final' : null,
        ]);
        $parameters = array_map(self::parameter(...), $method->getParameters());
        $return = $method->getReturnType() instanceof \ReflectionType ? ': '.$method->getReturnType() : '';

        return ([] === $modifiers ? '' : implode(' ', $modifiers).' ').$method->getName().'('.implode(', ', $parameters).')'.$return;
    }

    private static function parameter(\ReflectionParameter $parameter): string
    {
        $type = $parameter->getType() instanceof \ReflectionType ? $parameter->getType().' ' : '';
        $text = $type.($parameter->isPassedByReference() ? '&' : '').($parameter->isVariadic() ? '...' : '').'$'.$parameter->getName();
        if ($parameter->isDefaultValueAvailable()) {
            $text .= ' = '.($parameter->isDefaultValueConstant() ? (string) $parameter->getDefaultValueConstantName() : self::value($parameter->getDefaultValue()));
        }

        return $text;
    }

    /**
     * @param \ReflectionAttribute<object> $attribute
     */
    private static function attribute(\ReflectionAttribute $attribute): string
    {
        $arguments = [];
        foreach ($attribute->getArguments() as $name => $value) {
            $arguments[] = (\is_string($name) ? $name.': ' : '').self::value($value);
        }

        return '#['.$attribute->getName().'('.implode(', ', $arguments).')]';
    }

    private static function caseValue(\ReflectionClassConstant $constant): string
    {
        $value = $constant->getValue();
        if ($constant->isEnumCase()) {
            return $value instanceof \BackedEnum ? ' = '.self::value($value->value) : '';
        }

        return ' = '.self::value($value);
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            $value instanceof \UnitEnum => $value::class.'::'.$value->name,
            \is_object($value) => 'new '.$value::class,
            \is_array($value) => '['.implode(', ', array_map(
                static fn (int|string $key, mixed $item): string => (array_is_list($value) ? '' : self::value($key).' => ').self::value($item),
                array_keys($value),
                $value,
            )).']',
            default => var_export($value, true),
        };
    }
}
