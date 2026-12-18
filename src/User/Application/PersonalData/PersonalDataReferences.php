<?php

declare(strict_types=1);

namespace App\User\Application\PersonalData;

use App\Shared\Application\PersonalData\PersonalDataReferenceProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every foreign key to `user` => the kind of record it marks: the core references of PersonalDataCatalog and those the
 * installed plugins contribute (ADR 052 amendment of #2464).
 */
final readonly class PersonalDataReferences
{
    /**
     * @param iterable<PersonalDataReferenceProviderInterface> $providers
     *
     * @psalm-suppress PossiblyUnusedMethod Autowired.
     */
    public function __construct(
        #[AutowireIterator(PersonalDataReferenceProviderInterface::TAG)]
        private iterable $providers,
    ) {
    }

    /**
     * @return array<string, string> `table.column` => kind of record
     *
     * @throws \LogicException when a plugin lists a reference twice, or with a kind the catalog does not have or the
     *                         account removal does not keep
     */
    public function all(): array
    {
        $references = PersonalDataCatalog::REFERENCES;
        foreach ($this->providers as $provider) {
            foreach ($provider->personalDataReferences() as $reference => $kind) {
                if (isset($references[$reference])) {
                    throw new \LogicException(\sprintf('%s lists the personal data reference "%s", which is already listed.', $provider::class, $reference));
                }
                $category = PersonalDataCatalog::TYPES[$kind] ?? null;
                if (null === $category || PersonalDataTreatment::Kept !== PersonalDataCatalog::CATEGORIES[$category]) {
                    throw new \LogicException(\sprintf('%s lists "%s" as "%s"; a plugin may use only a kind of record the account removal keeps.', $provider::class, $reference, $kind));
                }

                $references[$reference] = $kind;
            }
        }

        return $references;
    }
}
