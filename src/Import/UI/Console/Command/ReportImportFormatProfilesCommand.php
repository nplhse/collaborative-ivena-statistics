<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Command;

use App\Import\Application\Contracts\ImportFormatProfileReaderInterface;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Summarises the IVENA export variants in use, per hospital and import type, from the stored format profiles (#1993).
 * Read only.
 */
#[AsCommand(
    name: 'app:import:format-profiles',
    description: 'Summarise the file format variants of allocation and closure imports per hospital and import type.',
)]
final readonly class ReportImportFormatProfilesCommand
{
    public function __construct(
        private ImportFormatProfileReaderInterface $query,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Limit to one hospital id')]
        ?int $hospital = null,
        #[Option(description: 'Limit to one import type (allocation or closure)')]
        ?string $type = null,
    ): int {
        $importType = null;
        if (null !== $type) {
            $importType = match (strtolower($type)) {
                'allocation' => ImportType::ALLOCATION,
                'closure' => ImportType::CLOSURE,
                default => null,
            };
            if (null === $importType) {
                $io->error(\sprintf('Unknown import type "%s"; use allocation or closure.', $type));

                return Command::INVALID;
            }
        }

        /** @var array<string, array{hospital: string, type: string, variant: string, imports: int, last_id: int, last_at: \DateTimeImmutable}> $variants */
        $variants = [];
        $withoutProfile = 0;
        foreach ($this->query->imports($hospital, $importType) as $import) {
            $profile = $import['profile'];
            if (!$profile instanceof ImportFileFormatProfile) {
                ++$withoutProfile;
                continue;
            }
            $variant = $profile->variant();
            $key = $import['hospital']."\0".$import['type']->value."\0".$variant;
            $entry = $variants[$key] ?? [
                'hospital' => $import['hospital'],
                'type' => $import['type']->value,
                'variant' => $variant,
                'imports' => 0,
                'last_id' => $import['id'],
                'last_at' => $import['created_at'],
            ];
            ++$entry['imports'];
            // Imports come in order of their id, so the last one seen is the latest.
            $entry['last_id'] = $import['id'];
            $entry['last_at'] = $import['created_at'];
            $variants[$key] = $entry;
        }

        if ([] === $variants) {
            $io->note('No import has a format profile yet. A run (or reprocess) of an import records it.');
        } else {
            uasort($variants, static fn (array $a, array $b): int => [$a['hospital'], $a['type'], -$a['imports']] <=> [$b['hospital'], $b['type'], -$b['imports']]);
            $io->table(
                ['Hospital', 'Type', 'Variant', 'Imports', 'Latest import'],
                array_values(array_map(static fn (array $entry): array => [
                    $entry['hospital'],
                    $entry['type'],
                    $entry['variant'],
                    $entry['imports'],
                    \sprintf('#%d (%s)', $entry['last_id'], $entry['last_at']->format('Y-m-d')),
                ], $variants)),
            );
        }

        $io->writeln(\sprintf('Variants: %d. Imports without a format profile: %d.', \count($variants), $withoutProfile));

        return Command::SUCCESS;
    }
}
