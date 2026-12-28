<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\HospitalNotes;

use App\Plugin\Contract\PersonalDataKind;
use App\Plugin\Contract\PluginBundleInterface;
use App\Plugin\Contract\PluginDataTable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A plugin without encounter schema that stores hospital and personal data (#2894): one table of notes per hospital,
 * with the author and the name the author signed with. It takes part in the hospital data removal and the account
 * removal with the participants of the Shared context. Registered in the test environment only.
 */
final class HospitalNotesTestBundle extends AbstractBundle implements PluginBundleInterface
{
    #[\Override]
    public static function pluginKey(): string
    {
        return 'hospital_notes_test';
    }

    #[\Override]
    public static function displayName(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_notes_test.plugin.name', domain: 'hospital_notes_test');
    }

    #[\Override]
    public static function dataTables(): array
    {
        return [
            PluginDataTable::withHospital('test_hospital_note', personColumns: ['author_id' => PersonalDataKind::PluginEntry]),
        ];
    }

    #[\Override]
    public function getPath(): string
    {
        return __DIR__;
    }

    #[\Override]
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['HospitalNotesTest' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => $this->getPath().'/Entity',
            'prefix' => __NAMESPACE__.'\Entity',
        ]]]]);
        $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => [
            __NAMESPACE__.'\Migrations' => $this->getPath().'/Migrations',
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
