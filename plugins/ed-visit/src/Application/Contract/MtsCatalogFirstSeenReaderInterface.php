<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Contract;

use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;

/**
 * Reads for the provisional MTS catalog entries of codes seen for the first time (ADR 032, #1157).
 */
interface MtsCatalogFirstSeenReaderInterface
{
    /**
     * Codes of the kind stored in `ed_visit` (initial triage and retriage), ordered by code.
     *
     * @return array<string, \DateTimeImmutable> code => creation time of the oldest visit with it
     */
    public function storedCodes(MtsCatalogKind $kind): array;

    /**
     * The given codes that resolve: an entry of the kind with any status, or an alias code of the kind.
     *
     * @param list<string> $codes
     *
     * @return list<string>
     */
    public function knownCodes(MtsCatalogKind $kind, array $codes): array;
}
