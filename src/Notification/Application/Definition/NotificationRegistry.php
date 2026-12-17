<?php

declare(strict_types=1);

namespace App\Notification\Application\Definition;

/**
 * All notification types of the application, keyed by type identifier.
 * The type map is built and validated at container compile time.
 */
final class NotificationRegistry
{
    /** @var array<string, NotificationDefinition> */
    private array $definitions = [];

    /**
     * @param array<string, class-string<AppNotification>> $types
     *
     * @psalm-suppress PossiblyUnusedMethod Wired by the container; NotificationDefinitionPass sets the type map.
     */
    public function __construct(
        private readonly array $types = [],
    ) {
    }

    public function get(string $type): NotificationDefinition
    {
        if (isset($this->definitions[$type])) {
            return $this->definitions[$type];
        }

        $class = $this->types[$type] ?? throw UnknownNotificationTypeException::forType($type);
        $definition = self::readDefinition($class) ?? throw UnknownNotificationTypeException::forType($type);

        return $this->definitions[$type] = $definition;
    }

    /**
     * The notification class of a type, e.g. to hand an instance to Symfony Notifier.
     *
     * @return class-string<AppNotification>
     */
    public function className(string $type): string
    {
        return $this->types[$type] ?? throw UnknownNotificationTypeException::forType($type);
    }

    /**
     * The parameters of an entry for one reader, see {@see AppNotification::displayParameters()}. A type that is no
     * longer registered keeps its stored parameters.
     *
     * @param array<string, scalar|null> $parameters
     *
     * @return array<string, scalar|null>
     */
    public function displayParameters(string $type, array $parameters, string $locale): array
    {
        $class = $this->types[$type] ?? null;

        return null === $class ? $parameters : $class::displayParameters($parameters, $locale);
    }

    /**
     * @return list<NotificationDefinition>
     */
    public function definitions(): array
    {
        return array_map($this->get(...), array_keys($this->types));
    }

    /**
     * @param class-string $class
     */
    public static function readDefinition(string $class): ?NotificationDefinition
    {
        $attributes = new \ReflectionClass($class)->getAttributes(NotificationDefinition::class);

        return [] === $attributes ? null : $attributes[0]->newInstance();
    }
}
