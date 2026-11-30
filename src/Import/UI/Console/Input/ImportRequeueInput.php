<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Input;

use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Validator\Constraints as Assert;

final class ImportRequeueInput
{
    #[Option(description: 'Show which imports would be dispatched without persisting or dispatching', name: 'dry-run')]
    public bool $dryRun = false;

    #[Option(description: 'Start from this import ID', name: 'from-id')]
    #[Assert\Positive]
    public int $fromId = 1;

    #[Option(description: 'Limit the number of imports to process')]
    #[Assert\Positive]
    public ?int $limit = null;

    #[Option(description: 'Process only this import ID', name: 'only-id')]
    #[Assert\Positive]
    public ?int $onlyId = null;

    #[Option(description: 'Process only these import IDs (comma-separated)', name: 'only-ids')]
    public ?string $onlyIds = null;

    #[Option(description: 'Resume the latest incomplete batch run')]
    public bool $resume = false;

    #[Option(description: 'Resume a specific batch run by ID', name: 'run-id')]
    #[Assert\Positive]
    public ?int $runId = null;

    #[Option(description: 'Max dispatch attempts per import before critical exit', name: 'max-retries-per-import')]
    #[Assert\Positive]
    public int $maxRetriesPerImport = 3;

    #[Option(description: 'Username of the user who started these runs and is told about their outcome', name: 'notify-user')]
    public ?string $notifyUser = null;

    /**
     * Parses --only-ids: null when the option is missing or blank, otherwise the
     * numeric ids in order; tokens that are not plain digits are skipped.
     *
     * @return list<int>|null
     */
    public function onlyIdList(): ?array
    {
        if (null === $this->onlyIds || '' === trim($this->onlyIds)) {
            return null;
        }

        $ids = [];
        foreach (explode(',', $this->onlyIds) as $part) {
            $part = trim($part);
            if ('' === $part || !ctype_digit($part)) {
                continue;
            }

            $ids[] = (int) $part;
        }

        return $ids;
    }
}
