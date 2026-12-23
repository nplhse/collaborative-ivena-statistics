<?php

declare(strict_types=1);

namespace App\Content\UI\Console\Command;

use App\Content\Application\Contract\ContentIconUsageQueryInterface;
use App\Content\Application\Icon\ContentIconCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * Lists stored content icons that are not installed or not in the list editors choose from (#2569). Changes nothing.
 * Exits with 1 when an icon is not installed, because such a page cannot be saved without changing the icon.
 */
#[AsCommand(
    name: 'app:content:check-icons',
    description: 'List icons of pages, help articles, highlight blocks, cards and features that are not installed or not in the content icon list.',
)]
final readonly class CheckContentIconsCommand
{
    public function __construct(
        private ContentIconUsageQueryInterface $usages,
        private IconRendererInterface $iconRenderer,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->title('Check content icons');

        $usages = $this->usages->find();
        $rows = [];
        $missing = 0;
        foreach ($usages as $usage) {
            if (!$this->isInstalled($usage->icon)) {
                $rows[] = [$usage->location, $usage->icon, 'not installed'];
                ++$missing;
            } elseif (!ContentIconCatalog::contains($usage->icon)) {
                $rows[] = [$usage->location, $usage->icon, 'not in the list'];
            }
        }

        if ([] === $rows) {
            $io->success(sprintf('All %d stored icon(s) are installed and in the list.', \count($usages)));

            return Command::SUCCESS;
        }

        $io->table(['Where', 'Icon', 'Problem'], $rows);

        if ($missing > 0) {
            $io->error(sprintf('%d icon(s) are not installed. Choose another icon in the admin area or import it with ux:icons:import.', $missing));

            return Command::FAILURE;
        }

        $io->note('Icons outside the list stay valid. Editors see them as the current value until they choose another icon.');

        return Command::SUCCESS;
    }

    private function isInstalled(string $icon): bool
    {
        try {
            $this->iconRenderer->renderIcon($icon);
        } catch (IconNotFoundException) {
            return false;
        }

        return true;
    }
}
