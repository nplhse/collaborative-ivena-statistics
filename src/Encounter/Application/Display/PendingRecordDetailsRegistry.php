<?php

declare(strict_types=1);

namespace App\Encounter\Application\Display;

use App\Encounter\Contract\Display\PendingRecordDetails;
use App\Encounter\Contract\Display\PendingRecordDetailsProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Details of a pending record from the schema that stored it (extension point `encounter.pending_record_details`,
 * #1402). Callers check REVIEW on the record's hospital first.
 */
final readonly class PendingRecordDetailsRegistry
{
    /**
     * @param iterable<PendingRecordDetailsProviderInterface> $providers
     *
     * @psalm-suppress PossiblyUnusedMethod Autowired.
     */
    public function __construct(
        #[AutowireIterator(PendingRecordDetailsProviderInterface::TAG)]
        private iterable $providers,
    ) {
    }

    /**
     * @return PendingRecordDetails|null null when no provider knows the schema or the record is gone
     */
    public function detailsFor(string $schema, string $recordId): ?PendingRecordDetails
    {
        foreach ($this->providers as $provider) {
            if ($provider->supports($schema)) {
                return $provider->detailsFor($schema, $recordId);
            }
        }

        return null;
    }
}
