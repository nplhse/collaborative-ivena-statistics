<?php

declare(strict_types=1);

namespace App\Content\Domain\Enum;

/** The platform numbers of the key figures block (#433). The values are the keys of the dashboard metrics. */
enum PageKeyFigure: string
{
    case Allocations = 'allocations';
    case Hospitals = 'hospitals';
    case Users = 'users';
    case Imports = 'imports';

    /** Block data fields in the order in which the figures are shown. */
    public const array FIELDS = ['figure1', 'figure2', 'figure3', 'figure4'];

    public function translationKey(): string
    {
        return 'public.stats.'.$this->value;
    }
}
