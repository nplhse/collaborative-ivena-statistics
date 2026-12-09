<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;

/**
 * Stored format profiles of allocation and closure imports for the variant report (#1993).
 */
interface ImportFormatProfileReaderInterface
{
    /**
     * Imports in order of their id; `profile` is null when none was recorded yet (or it cannot be read).
     *
     * @return list<array{id: int, hospital: string, type: ImportType, created_at: \DateTimeImmutable, profile: ?ImportFileFormatProfile}>
     */
    public function imports(?int $hospitalId, ?ImportType $type): array;
}
