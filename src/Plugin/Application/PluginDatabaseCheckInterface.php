<?php

declare(strict_types=1);

namespace App\Plugin\Application;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A check of database objects that plugins supply, for `app:plugin:status` (ADR 059, "Database checks run in
 * app:plugin:status --strict after the migrations"). A context that reads plugin tables implements it, so the plugin
 * context does not depend on that context. Not part of the plugin API: only the application implements it.
 */
#[AutoconfigureTag(self::TAG)]
interface PluginDatabaseCheckInterface
{
    public const string TAG = 'app.plugin_database_check';

    /**
     * @return list<string> one message per problem; each names the plugin and the database object
     */
    public function problems(): array;
}
