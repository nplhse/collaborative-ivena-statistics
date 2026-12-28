<?php

declare(strict_types=1);

namespace App\Allocation\UI\Console\Input;

use App\Allocation\Application\ReferenceCatalog\ReferenceCatalogImportMode;
use Symfony\Component\Console\Attribute\Option;

final class ImportReferenceCatalogInput
{
    #[Option(description: 'Path to the reference catalog package (JSON) (default: catalog.json in app.backup.reference_dir, var/reference)')]
    public ?string $source = null;

    #[Option(description: 'add: insert missing rows, never change existing ones. replace: restore the whole catalog from a complete package')]
    public ReferenceCatalogImportMode $mode = ReferenceCatalogImportMode::Add;

    #[Option(description: 'Write the rows; without it the command only shows what the import would do')]
    public bool $apply = false;

    #[Option(description: 'ID of the user recorded as creator of the new rows (default: the first active administrator)')]
    public ?string $user = null;
}
