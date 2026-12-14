<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Input;

use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Validator\Constraints as Assert;

final class ImportRequeueInput
{
    #[Option(description: 'Persist checkpoints and dispatch the imports; without it the command only lists what it would dispatch')]
    public bool $apply = false;

    #[Option(description: 'Start from this import ID', name: 'from-id')]
    #[Assert\Positive]
    public int $fromId = 1;

    #[Option(description: 'Limit the number of imports to process')]
    #[Assert\Positive]
    public ?int $limit = null;

    /** @var list<string> */
    #[Option(description: 'Process only these import IDs (repeatable, or comma-separated)')]
    public array $import = [];

    #[Option(description: 'Resume the latest incomplete batch run')]
    public bool $resume = false;

    #[Option(description: 'Resume a specific batch run by ID', name: 'run-id')]
    #[Assert\Positive]
    public ?int $runId = null;

    #[Option(description: 'Max dispatch attempts per import before critical exit', name: 'max-retries-per-import')]
    #[Assert\Positive]
    public int $maxRetriesPerImport = 3;

    #[Option(description: 'ID of the user who started these runs and is told about their outcome', name: 'notify-user')]
    public ?string $notifyUser = null;

    /**
     * The IDs of --import in the order given (each value may hold several, comma-separated), or null without it.
     *
     * @return non-empty-list<int>|null
     *
     * @throws \InvalidArgumentException when a value is not a positive integer ID
     */
    public function importIds(): ?array
    {
        if ([] === $this->import) {
            return null;
        }

        $ids = [];
        foreach ($this->import as $value) {
            foreach (explode(',', $value) as $token) {
                $token = trim($token);
                if (!ctype_digit($token) || 0 === (int) $token) {
                    throw new \InvalidArgumentException(\sprintf('--import expects IDs of imports, not "%s".', $token));
                }

                $ids[] = (int) $token;
            }
        }

        return $ids;
    }
}
