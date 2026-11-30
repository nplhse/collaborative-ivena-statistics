<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Input;

use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Validator\Constraints as Assert;

final class RepairIndicationCorruptionInput
{
    #[Option(description: 'Report merges and imports without writing or dispatching', name: 'dry-run')]
    public bool $dryRun = false;

    #[Option(description: 'Only consider quote-broken imports created on/after this date (YYYY-MM-DD). Default: 2025-05-01', name: 'since')]
    public string $since = '2025-05-01';

    #[Option(description: 'Limit discovery and requeue to this import ID', name: 'only-import-id')]
    #[Assert\Positive]
    public ?int $onlyImportId = null;

    #[Option(description: 'Skip IndicationRaw rehash/merge', name: 'skip-merge')]
    public bool $skipMerge = false;

    #[Option(description: 'Skip targeted requeue of quote-broken imports', name: 'skip-requeue')]
    public bool $skipRequeue = false;

    #[Option(description: 'Skip projection rebuild for merge-affected imports', name: 'skip-projection')]
    public bool $skipProjection = false;

    /**
     * Parses --since as a strict YYYY-MM-DD date at midnight; null when it is not a valid
     * calendar date (for example 2025-02-30 or free text).
     */
    public function sinceDate(): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->since);
        if (!$date instanceof \DateTimeImmutable) {
            return null;
        }

        $errors = \DateTimeImmutable::getLastErrors();
        if (\is_array($errors) && (0 !== $errors['warning_count'] || 0 !== $errors['error_count'])) {
            return null;
        }

        return $date;
    }
}
