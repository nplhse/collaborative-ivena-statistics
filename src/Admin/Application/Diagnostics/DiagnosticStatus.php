<?php

declare(strict_types=1);

namespace App\Admin\Application\Diagnostics;

/**
 * Rating of one line of the system diagnostics page (#2666). Info is a value shown without a rating.
 */
enum DiagnosticStatus: string
{
    case Ok = 'ok';
    case Info = 'info';
    case Warning = 'warning';
    case Error = 'error';

    /** Badge colour of the admin theme. */
    public function color(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Info => 'secondary',
            self::Warning => 'warning',
            self::Error => 'danger',
        };
    }
}
