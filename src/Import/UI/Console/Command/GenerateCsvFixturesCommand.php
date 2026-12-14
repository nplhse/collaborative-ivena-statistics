<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(
    name: 'app:dev:generate-encoding-csv',
    description: 'Generate CSV encoding fixtures (dev/test only).',
)]
final readonly class GenerateCsvFixturesCommand
{
    public function __construct(
        private KernelInterface $kernel,
        private Filesystem $fs = new Filesystem(),
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Directory to write the fixtures to (default: tests/Import/Fixtures/csv of the project)', name: 'output-dir')]
        ?string $outputDir = null,
    ): int {
        if (!\in_array($this->kernel->getEnvironment(), ['dev', 'test'], true)) {
            $io->error(sprintf('Forbidden in "%s" environment.', $this->kernel->getEnvironment()));

            return Command::FAILURE;
        }

        // The default rewrites the tracked fixtures of the encoding tests; tests pass a temporary directory (#2014).
        $dir = $outputDir ?? $this->kernel->getProjectDir().'/tests/Import/Fixtures/csv';
        $this->fs->mkdir($dir);

        $csv = <<<CSV
Straße;Straße;KHS-Versorgungsgebiet/Bezirk?;Ärztlich-Begleitet
Neue Straße;Neue Straße;Leitstelle Nord/1;ja
Neue Straße;Neue Straße;Leitstelle Nord/1;ja

CSV;

        $w = static fn (string $name, string $bytes): int|false => file_put_contents($dir.'/'.$name, $bytes);

        $w('utf8.csv', $csv);
        $w('utf8_bom.csv', "\xEF\xBB\xBF".$csv);

        $converted = iconv('UTF-8', 'ISO-8859-1', $csv);
        if (false === $converted) {
            throw new \RuntimeException('iconv failed to convert CSV to ISO-8859-1');
        }
        $w('iso8859_1.csv', $converted);

        $io->success("Fixtures written to $dir");

        return Command::SUCCESS;
    }
}
