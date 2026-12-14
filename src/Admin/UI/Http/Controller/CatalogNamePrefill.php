<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller;

use App\Admin\UI\Http\Controller\Import\ImportQualityController;
use Symfony\Component\HttpFoundation\Request;

/**
 * Name for a new catalog entry, prefilled from the "Create" link of the import quality page (#2113).
 *
 * Only prefills the form; the entry is saved when the administrator submits it.
 */
final class CatalogNamePrefill
{
    private const int MAX_LENGTH = 255;

    public static function fromRequest(?Request $request): ?string
    {
        $name = trim($request?->query->getString(ImportQualityController::PREFILL_NAME) ?? '');

        return '' === $name ? null : mb_substr($name, 0, self::MAX_LENGTH);
    }
}
