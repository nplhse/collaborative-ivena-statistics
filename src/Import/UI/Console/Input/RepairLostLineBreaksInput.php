<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Input;

use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Validator\Constraints as Assert;

final class RepairLostLineBreaksInput
{
    #[Option(description: 'Report affected imports without writing', name: 'dry-run')]
    public bool $dryRun = false;

    #[Option(description: 'Limit to one import type: Closure or Allocation', name: 'type')]
    #[Assert\Choice(choices: ['Closure', 'Allocation'])]
    public ?string $type = null;

    #[Option(description: 'Limit to this import ID', name: 'only-import-id')]
    #[Assert\Positive]
    public ?int $onlyImportId = null;
}
