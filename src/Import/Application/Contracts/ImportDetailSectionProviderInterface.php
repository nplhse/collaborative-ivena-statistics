<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Application\DTO\ImportDetailSection;
use App\Import\Domain\Entity\Import;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Adds a section to the detail page of an import of any type (for example the match decisions a reprocess
 * carried over, ADR 050). Unlike the type section of an import type extension, any context can contribute,
 * for imports it did not create. Import does not depend on it.
 *
 * The provider decides who sees its section: the page only checks that the user may view the import.
 */
#[AutoconfigureTag(self::TAG)]
interface ImportDetailSectionProviderInterface
{
    public const string TAG = 'import.detail_section';

    /**
     * The section for this import, or null when there is nothing to show or the current user may not see it.
     */
    public function section(Import $import): ?ImportDetailSection;
}
