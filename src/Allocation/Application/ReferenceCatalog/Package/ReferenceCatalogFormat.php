<?php

declare(strict_types=1);

namespace App\Allocation\Application\ReferenceCatalog\Package;

/**
 * Identity of the reference catalog package format (ADR 020).
 *
 * Exports always use the current version. Version 1 has no districts (ADR 041) and
 * versions 1 and 2 have aliases of departments and specialities only; both can still be read.
 */
final class ReferenceCatalogFormat
{
    public const string NAME = 'ivena-reference-catalog';

    public const int VERSION = 3;

    public const int VERSION_WITHOUT_DISTRICTS = 1;

    public const int VERSION_WITHOUT_LOOKUP_ALIASES = 2;

    public const array SUPPORTED_VERSIONS = [self::VERSION_WITHOUT_DISTRICTS, self::VERSION_WITHOUT_LOOKUP_ALIASES, self::VERSION];

    public const string CHECKSUM_ALGORITHM = 'sha256';
}
