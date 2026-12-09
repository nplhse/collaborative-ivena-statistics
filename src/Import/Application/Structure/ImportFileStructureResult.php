<?php

declare(strict_types=1);

namespace App\Import\Application\Structure;

use App\Import\Domain\ValueObject\ImportFileFormatProfile;

/**
 * What one read of a source file found: a structure problem (#1005) and the format profile (#1993). Both are null
 * when the file has no readable header.
 */
final readonly class ImportFileStructureResult
{
    public function __construct(
        public ?ImportFileStructureProblem $problem,
        public ?ImportFileFormatProfile $profile,
    ) {
    }
}
