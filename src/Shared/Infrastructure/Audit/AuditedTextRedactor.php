<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Audit;

use App\Shared\Application\Redaction\RedactionReason;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Redacts the text of an audited contribution without keeping a copy in the audit log (ADR 052, section 6), in one
 * transaction:
 *
 * 1. the change is written while the field-level audit of the entity class is suppressed, so no entry stores the
 *    removed text as `old`;
 * 2. the text field is set to `null` in the earlier audit entries of the entity, including the one that created it;
 * 3. one entry with the intent `comment.redacted` records entity, actor, time, reason category and the number of
 *    earlier entries changed, without the removed or the new text.
 */
final readonly class AuditedTextRedactor
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AuditContext $auditContext,
        private AuditPersonalValueEraser $eraser,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param callable(): void $change changes the text field of the entity; further work in the same transaction
     *                                 (such as copies of the text outside the audit log) goes here as well
     */
    public function redact(object $entity, string $field, callable $change, RedactionReason $reason, User $actor): void
    {
        $entityClass = $this->entityManager->getClassMetadata($entity::class)->getName();
        $identifier = $this->entityManager->getClassMetadata($entityClass)->getIdentifierValues($entity);
        $entityId = (string) (array_values($identifier)[0] ?? throw new \LogicException('Only a stored entity can be redacted.'));

        $this->entityManager->wrapInTransaction(function () use ($entityClass, $entityId, $field, $change, $reason, $actor): void {
            $this->auditContext->pushSuppressedEntityAudit([$entityClass]);
            try {
                $change();
                $this->entityManager->flush();
            } finally {
                $this->auditContext->popSuppressedEntityAudit();
            }

            $erased = $this->eraser->eraseFieldsOfEntities($entityClass, [$entityId], [$field]);

            $this->entityManager->persist(new AuditEntry(
                $this->clock->now(),
                $this->auditContext->ensureRequestId(static fn (): string => Uuid::v7()->toRfc4122()),
                $actor,
                $this->auditContext->getOrigin() ?? AuditContext::ORIGIN_HTTP,
                'update',
                $entityClass,
                $entityId,
                [],
                [
                    'intent' => AuditEntry::INTENT_COMMENT_REDACTED,
                    'intent_metadata' => [
                        'reason' => $reason->value,
                        'erased_entries' => $erased,
                    ],
                    ...$this->auditContext->requestMetadata(),
                ],
                $this->auditContext->getSessionRef(),
            ));
            $this->entityManager->flush();
        });
    }
}
