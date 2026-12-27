<?php

declare(strict_types=1);

namespace App\Plugin\UI\Console\Command;

use App\Plugin\Application\PluginStatus;
use App\Plugin\Infrastructure\PluginDataTables;
use App\Plugin\Infrastructure\PluginStatusReader;
use App\Plugin\Infrastructure\Repository\RegisteredPluginRepository;
use App\Shared\Application\Plugin\PluginObligationCheckInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The data of the page "Plugins" on the console (ADR 057, "Plugin operations"): installed plugins, their API range,
 * migrations and components, and data whose plugin is not installed. With --strict it exits with 1 when a plugin is
 * incompatible, has new migrations, has executed migrations whose class is gone, has no registered bundle or declares a
 * plugin key recorded for another package, or when a plugin obligation check reports a problem (#2893), so a deploy
 * can stop. It records plugin keys it sees for the first time with their package
 * (ADR 059), with or without --strict.
 */
#[AsCommand(
    name: 'app:plugin:status',
    description: 'Show the installed plugins, their plugin API range, migrations and components, and data without an installed plugin.',
)]
final readonly class PluginStatusCommand
{
    public function __construct(
        private PluginStatusReader $reader,
        private RegisteredPluginRepository $registeredPlugins,
        private PluginDataTables $dataTables,
        private TranslatorInterface $translator,
        /** @var iterable<PluginObligationCheckInterface> */
        #[AutowireIterator(PluginObligationCheckInterface::TAG)]
        private iterable $obligationChecks = [],
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Exit with 1 when a plugin is incompatible, declares no plugin API range, has new migrations, executed migrations whose class is gone, no registered bundle, a plugin key of another package or a broken plugin obligation')]
        bool $strict = false,
    ): int {
        $status = $this->reader->read();
        $this->registeredPlugins->record($status->keys, $this->dataTables->normalized());

        $obligations = [];
        foreach ($this->obligationChecks as $check) {
            $obligations = [...$obligations, ...$check->problems()];
        }

        return $this->render($io, $status, $strict, $obligations);
    }

    /**
     * The output for a given status, apart from reading it, so that every state can be tested.
     *
     * @param list<string> $obligations problems of the plugin obligation checks (#2893)
     */
    public function render(SymfonyStyle $io, PluginStatus $status, bool $strict, array $obligations = []): int
    {
        $io->title(\sprintf('Plugins (plugin API %s)', $status->apiVersion));

        if ([] === $status->plugins) {
            $io->text('No plugin is installed.');
        }

        foreach ($status->plugins as $plugin) {
            $rows = [
                ['Plugin key', null === $plugin->key ? 'bundle not registered' : $plugin->key->key],
                ['Version', $plugin->version],
                ['Plugin API', null === $plugin->apiRange ? 'not declared' : \sprintf('%s (%s)', $plugin->apiRange, $plugin->compatible ? 'compatible' : 'incompatible')],
                ['Migrations', \sprintf('%d executed, %d new, %d executed unavailable', $plugin->migrations->executed, $plugin->migrations->new, $plugin->migrations->executedUnavailable)],
            ];
            foreach ($plugin->components as $component) {
                $rows[] = [$component['label']->trans($this->translator, 'en'), [] === $component['identifiers'] ? '-' : implode(', ', $component['identifiers'])];
            }

            $io->section($plugin->name);
            $io->table([], $rows);
        }

        $io->section('Data without an installed plugin');
        if (0 === $status->withoutPluginCount()) {
            $io->text('None.');
        }
        foreach ($status->withoutPlugin as $kind) {
            if ([] === $kind['entries']) {
                continue;
            }

            $io->text($kind['label']->trans($this->translator, 'en').':');
            $io->listing(array_map(
                fn (string $identifier): string => \sprintf('%s: %s', $identifier, $kind['entries'][$identifier]->trans($this->translator, 'en')),
                array_keys($kind['entries']),
            ));
        }

        $problems = [...$status->problems(), ...$obligations];
        if ([] === $problems) {
            return Command::SUCCESS;
        }

        if ($strict) {
            $io->error($problems);

            return Command::FAILURE;
        }

        $io->warning($problems);

        return Command::SUCCESS;
    }
}
