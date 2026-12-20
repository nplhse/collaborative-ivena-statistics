<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Query;

use Symfony\Component\HttpKernel\Attribute\ValueResolver;

/**
 * Maps the query string of a list page to a DTO like #[MapQueryString], but drops each invalid value silently, so the
 * DTO default applies for that value (#1796, #2874).
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class MapFilterQuery extends ValueResolver
{
    public function __construct()
    {
        parent::__construct(FilterQueryValueResolver::class);
    }
}
