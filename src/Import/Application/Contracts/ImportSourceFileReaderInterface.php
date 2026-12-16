<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Domain\Enum\ImportType;

interface ImportSourceFileReaderInterface
{
    /**
     * Imports of the given types whose source file has not been removed, in order of their id.
     *
     * @param list<ImportType> $types
     * @param int|null         $hospitalId only the imports of this hospital
     *
     * @return list<array{id: int, hospital_id: int, file_path: string}>
     */
    public function sourceFiles(array $types, ?int $hospitalId = null): array;
}
