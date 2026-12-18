<?php

declare(strict_types=1);

namespace App\Plugin\Contract;

/**
 * Marks the Symfony bundle of a plugin (ADR 057). The application imports the bundle's `config/routes.php` (if it has
 * one), so enabling the bundle in `config/bundles.php` needs no route file in the application. The bundle registers
 * its services, Doctrine mapping and migrations path itself. What a plugin adds follows from the extension points it
 * implements; an encounter schema plugin also implements EncounterPluginBundleInterface.
 */
interface PluginBundleInterface
{
}
