<?php

declare(strict_types=1);

namespace App\Plugin\UI\Console\Command;

use App\Plugin\Application\PluginStatus;
use App\Plugin\Infrastructure\PluginStatusReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The data of the page "Plugins" on the console (ADR 057, "Plugin operations"): installed plugins, their API range,
 * migrations and components, and data whose plugin is not installed. With --strict it exits with 1 when a plugin is
 * incompatible, has new migrations or has executed migrations whose class is gone, so a deploy can stop.
 */
#[AsCommand(
    name: 'app:plugin:status',
    description: 'Show the installed plugins, their plugin API range, migrations and components, and data without an installed plugin.',
)]
final readonly class PluginStatusCommand
{
    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private PluginStatusReader $reader,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Exit with 1 when a plugin is incompatible, has new migrations or executed migrations whose class is gone')]
        bool $strict = false,
    ): int {
        return $this->render($io, $this->reader->read(), $strict);
    }

    /** The output for a given status, apart from reading it, so that every state can be tested. */
    public function render(SymfonyStyle $io, PluginStatus $status, bool $strict): int
    {
        $io->title(\sprintf('Plugins (plugin API %s)', $status->apiVersion));

        if ([] === $status->plugins) {
            $io->text('No plugin is installed.');
        }

        foreach ($status->plugins as $plugin) {
            $rows = [
                ['Version', $plugin->version],
                ['Plugin API', \sprintf('%s (%s)', $plugin->apiRange, $plugin->compatible ? 'compatible' : 'incompatible')],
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

        $problems = $status->problems();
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
