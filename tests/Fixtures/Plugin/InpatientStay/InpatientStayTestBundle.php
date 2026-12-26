<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use App\Plugin\Contract\PersonalDataKind;
use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Contract\PluginRole;
use App\Plugin\Contract\PluginRolesInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Test-only encounter schema plugin `inpatient_stay` (ADR 037, #1274), enabled in `config/bundles.php` for the
 * `test` environment only. It contributes everything a schema bundle can, through the bundle alone: services,
 * Doctrine mapping, migrations path, routes (`config/routes.php`), templates (`@InpatientStayTest`), translations
 * (domain `inpatient_stay_test`), AssetMapper path and Stimulus controllers (`assets/`). It uses the plugin API in `docs/02-architecture/plugin-api.md`.
 */
final class InpatientStayTestBundle extends AbstractBundle implements EncounterPluginBundleInterface, PluginRolesInterface
{
    #[\Override]
    public static function pluginKey(): string
    {
        return 'inpatient_stay';
    }

    #[\Override]
    public static function dataTables(): array
    {
        return [
            PluginDataTable::withHospital('test_inpatient_stay'),
            PluginDataTable::withHospital('test_visit', personColumns: ['decided_by_id' => PersonalDataKind::DataPreparationDecision]),
        ];
    }

    #[\Override]
    public static function displayName(): TranslatableInterface
    {
        return new TranslatableMessage('inpatient_stay_test.plugin.name', domain: 'inpatient_stay_test');
    }

    #[\Override]
    public static function roles(): array
    {
        return [new PluginRole(InpatientStayUiAccess::ROLE, new TranslatableMessage('inpatient_stay_test.role', domain: 'inpatient_stay_test'))];
    }

    #[\Override]
    public function getPath(): string
    {
        return __DIR__;
    }

    #[\Override]
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['InpatientStayTest' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => $this->getPath().'/Entity',
            'prefix' => __NAMESPACE__.'\Entity',
        ]]]]);
        $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => [
            __NAMESPACE__.'\Migrations' => $this->getPath().'/Migrations',
        ]]);
        $builder->prependExtensionConfig('framework', ['asset_mapper' => ['paths' => [
            $this->getPath().'/assets',
        ]]]);
        $builder->prependExtensionConfig('stimulus', ['controller_paths' => [
            $this->getPath().'/assets/controllers',
        ]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[\Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('config/services.php');
    }
}
