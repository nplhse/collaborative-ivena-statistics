<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Doubles;

use App\Encounter\Contract\DataPrep\DataPrepCatalog;
use App\Encounter\Contract\DataPrep\DataPrepContributionInterface;
use App\Encounter\Contract\DataPrep\DataPrepLocalMap;
use App\Encounter\Contract\DataPrep\DataPrepReview;

/**
 * Data preparation contribution for registry and renderer tests: writes a minimal schema file and one profile
 * file per id into a test directory and answers with them.
 */
final readonly class StubDataPrepContribution implements DataPrepContributionInterface
{
    /**
     * @param list<string>          $profileFiles
     * @param list<DataPrepCatalog> $catalogs
     */
    private function __construct(
        private string $schema,
        private string $schemaFile,
        private array $profileFiles,
        private array $catalogs,
        private ?DataPrepLocalMap $localMap,
        private ?string $script,
        private ?DataPrepReview $review,
    ) {
    }

    /**
     * @param list<string>          $profiles      profile ids
     * @param string|null           $profileSchema schema the profiles name, the contribution's own by default
     * @param array<string, mixed>  $schemaExtra   entries added to or replacing those of the schema file
     * @param list<DataPrepCatalog> $catalogs
     */
    public static function inDirectory(string $directory, string $schema, array $profiles = [], ?string $profileSchema = null, array $schemaExtra = [], array $catalogs = [], ?DataPrepLocalMap $localMap = null, ?string $script = null, ?DataPrepReview $review = null): self
    {
        $schemaFile = $directory.'/'.$schema.'.json';
        file_put_contents($schemaFile, json_encode(['schema' => $schema, 'version' => 1, 'fields' => [], ...$schemaExtra], \JSON_THROW_ON_ERROR));
        $profileFiles = [];
        foreach ($profiles as $id) {
            $profileFiles[] = $file = $directory.'/'.$schema.'-'.$id.'.profile.json';
            file_put_contents($file, json_encode(['id' => $id, 'schema' => $profileSchema ?? $schema], \JSON_THROW_ON_ERROR));
        }

        return new self($schema, $schemaFile, $profileFiles, $catalogs, $localMap, $script, $review);
    }

    #[\Override]
    public function schema(): string
    {
        return $this->schema;
    }

    #[\Override]
    public function schemaFile(): string
    {
        return $this->schemaFile;
    }

    #[\Override]
    public function profileFiles(): array
    {
        return $this->profileFiles;
    }

    #[\Override]
    public function scriptFile(): ?string
    {
        return $this->script;
    }

    #[\Override]
    public function catalogs(): array
    {
        return $this->catalogs;
    }

    #[\Override]
    public function localMap(): ?DataPrepLocalMap
    {
        return $this->localMap;
    }

    #[\Override]
    public function review(): ?DataPrepReview
    {
        return $this->review;
    }

    #[\Override]
    public function messages(): array
    {
        return [];
    }
}
