<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\DataTable;

/**
 * One action of a DataTable row: a link to a route of the record.
 *
 * `routeParams` maps route parameters to row properties, `query` adds the same values to every row. A row does not
 * show the action when a route parameter is empty or `visibleProperty` is falsy, for example because the user may not
 * run it. The route itself must check the permission again.
 */
final readonly class DataTableRowAction
{
    /**
     * @param array<string, string> $routeParams
     * @param array<string, mixed>  $query
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $icon,
        public string $route,
        public array $routeParams = [],
        public array $query = [],
        public string $labelDomain = 'messages',
        public bool $primary = false,
        public ?string $visibleProperty = null,
    ) {
    }

    /**
     * @param self|array{key: string, label: string, icon: string, route: string, routeParams?: array<string, string>, query?: array<string, mixed>, labelDomain?: string, primary?: bool, visibleProperty?: string|null} $action
     */
    public static function fromMixed(array|self $action): self
    {
        return $action instanceof self ? $action : new self(...$action);
    }
}
