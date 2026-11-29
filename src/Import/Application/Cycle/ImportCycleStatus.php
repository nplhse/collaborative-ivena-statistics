<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

/**
 * How far a hospital's next allocation upload is behind its own usual cycle (#770).
 */
enum ImportCycleStatus: string
{
    case OnTrack = 'on_track';
    case Delayed = 'delayed';
    case Late = 'late';
}
