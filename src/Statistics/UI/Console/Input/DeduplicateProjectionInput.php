<?php

declare(strict_types=1);

namespace App\Statistics\UI\Console\Input;

use Symfony\Component\Console\Attribute\Option;

final class DeduplicateProjectionInput
{
    #[Option(description: 'Delete the duplicates; without it the command only reports them')]
    public bool $apply = false;
}
