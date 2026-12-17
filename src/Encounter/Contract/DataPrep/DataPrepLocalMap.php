<?php

declare(strict_types=1);

namespace App\Encounter\Contract\DataPrep;

/**
 * The private local map of a data preparation contribution (#1301): the template and example files offered for
 * download and the route of the contribution's page that explains its sections (#2737).
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the guide and the local map downloads.
 */
final readonly class DataPrepLocalMap
{
    /**
     * @param string $helpRoute route of the contribution's page that explains the sections and their allowed values
     *
     * @psalm-suppress PossiblyUnusedMethod Contract for encounter schema plugins (ADR 037).
     */
    public function __construct(
        public string $templateFile,
        public string $exampleFile,
        public string $helpRoute,
    ) {
    }
}
