<?php

declare(strict_types=1);

namespace App\Admin\Application\Diagnostics;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * One line of the system diagnostics page. Label and value are either text to show as it is (a version, an
 * extension name) or a message to translate.
 */
final readonly class DiagnosticItem
{
    public function __construct(
        public string|TranslatableMessage $label,
        public string|TranslatableMessage $value,
        public DiagnosticStatus $status,
    ) {
    }
}
