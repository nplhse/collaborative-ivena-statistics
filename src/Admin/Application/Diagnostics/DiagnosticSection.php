<?php

declare(strict_types=1);

namespace App\Admin\Application\Diagnostics;

final readonly class DiagnosticSection
{
    /**
     * @param string               $key   suffix of the translation key `diagnostics.section.<key>`
     * @param list<DiagnosticItem> $items
     */
    public function __construct(
        public string $key,
        public array $items,
    ) {
    }
}
