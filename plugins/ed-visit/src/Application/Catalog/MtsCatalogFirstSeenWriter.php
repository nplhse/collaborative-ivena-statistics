<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Catalog;

use App\Shared\Application\Audit\PluginAuditInterface;
use Cois\Plugin\EdVisit\Application\Contract\MtsCatalogFirstSeenReaderInterface;
use Cois\Plugin\EdVisit\Application\Contract\MtsCatalogRepositoryInterface;
use Cois\Plugin\EdVisit\Domain\Entity\MtsDiagram;
use Cois\Plugin\EdVisit\Domain\Entity\MtsIndicator;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogSource;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogStatus;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Creates provisional MTS catalog entries for codes seen for the first time (ADR 032, #1157).
 *
 * A code that resolves (an entry of the kind with any status, or an alias code of the kind) creates nothing. Every
 * other code becomes an entry with status `provisional`, source `first_seen`, the code as German name (the exchange
 * file carries codes, not labels) and its first-seen time. The insert ignores a conflict on the unique code, so
 * parallel imports of the same code create exactly one entry and never fail; codes are inserted in code order so two
 * imports never wait on each other crosswise.
 *
 * The rows are written with SQL, outside Doctrine's unit of work, so the writer adds the audit entries itself: one
 * `create` entry per created row with the intent `encounter.mts_catalog.first_seen_created`. It runs inside the
 * caller's transaction (the import's guarded commit), so a rolled back import creates nothing.
 */
final readonly class MtsCatalogFirstSeenWriter
{
    public const string INTENT = 'encounter.mts_catalog.first_seen_created';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private PluginAuditInterface $audit,
        private ClockInterface $clock,
        private MtsCatalog $catalog,
        private MtsCatalogFirstSeenReaderInterface $reader,
        private MtsCatalogRepositoryInterface $repository,
    ) {
    }

    /**
     * @param array<string, \DateTimeImmutable> $firstSeen     code => first-seen time; empty and invalid codes are ignored
     * @param array<string, mixed>              $auditMetadata what caused the creation, for example the import id
     *
     * @return list<string> codes of the created entries, ordered by code
     */
    public function record(MtsCatalogKind $kind, array $firstSeen, array $auditMetadata = []): array
    {
        $firstSeen = array_filter(
            $firstSeen,
            static fn (string $code): bool => 1 === preg_match('/^[a-z0-9_]{1,64}$/', $code),
            \ARRAY_FILTER_USE_KEY,
        );
        if ([] === $firstSeen) {
            return [];
        }

        $known = $this->reader->knownCodes($kind, array_map(strval(...), array_keys($firstSeen)));
        $unknown = array_diff_key($firstSeen, array_flip($known));
        ksort($unknown, \SORT_STRING);

        $now = $this->clock->now();
        $created = [];
        foreach ($unknown as $code => $seenAt) {
            $code = (string) $code;
            $id = $this->repository->insertProvisional($kind, $code, $seenAt, $now);
            if (null === $id) {
                continue;
            }

            $created[] = $code;
            $this->recordCreation($kind, $id, $code, $seenAt, $auditMetadata);
        }

        if ([] !== $created) {
            $this->entityManager->flush();
            $this->catalog->reset();
        }

        return $created;
    }

    /**
     * @param array<string, mixed> $auditMetadata
     */
    private function recordCreation(MtsCatalogKind $kind, string $id, string $code, \DateTimeImmutable $seenAt, array $auditMetadata): void
    {
        $this->audit->recordCreation(
            self::INTENT,
            ['kind' => $kind->value, 'code' => $code, ...$auditMetadata],
            MtsCatalogKind::Diagram === $kind ? MtsDiagram::class : MtsIndicator::class,
            $id,
            [
                'code' => $code,
                'germanName' => $code,
                'source' => MtsCatalogSource::FirstSeen->value,
                'status' => MtsCatalogStatus::Provisional->value,
                'firstSeenAt' => $seenAt->format(\DateTimeInterface::ATOM),
            ],
        );
    }
}
