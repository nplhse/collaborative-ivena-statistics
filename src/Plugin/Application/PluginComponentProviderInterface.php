<?php

declare(strict_types=1);

namespace App\Plugin\Application;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A kind of component that plugins contribute, for the page "Plugins" and `app:plugin:status` (ADR 057). A context
 * that plugins extend implements it, for example Encounter with its encounter schemas, so the plugin context does not
 * depend on that context. Not part of the plugin API: only the application implements it.
 */
#[AutoconfigureTag(self::TAG)]
interface PluginComponentProviderInterface
{
    public const string TAG = 'app.plugin_component_provider';

    /** Name of the kind of component, for example "Encounter schemas". */
    public function label(): TranslatableInterface;

    /**
     * Identifiers of the components whose code lies in the given installation folder of a plugin package.
     *
     * @return list<string>
     */
    public function componentsIn(string $installPath): array;

    /**
     * Components that have data but whose plugin is not installed, by identifier, with a short description of the
     * data, for example the number of imports.
     *
     * @return array<string, TranslatableInterface>
     */
    public function withoutPlugin(): array;
}
