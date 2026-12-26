<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Audit;

use App\Shared\Application\Audit\PluginAuditInterface;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class PluginAudit implements PluginAuditInterface
{
    public function __construct(
        private AuditContext $auditContext,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function run(string $action, array $metadata, \Closure $work): mixed
    {
        $this->auditContext->beginIntent($action, $metadata);
        try {
            return $work();
        } finally {
            $this->auditContext->endIntent();
        }
    }

    #[\Override]
    public function addToRunning(string $key, array $entry): bool
    {
        $running = $this->auditContext->getCurrentIntent();
        if (null === $running) {
            return false;
        }

        $metadata = $running['metadata'];
        $metadata[$key][] = $entry;
        $this->auditContext->endIntent();
        $this->auditContext->beginIntent($running['name'], $metadata);

        return true;
    }

    #[\Override]
    public function actAs(User $user, \Closure $work): mixed
    {
        $previous = $this->auditContext->getActorUserId();
        $this->auditContext->setActorUserId($user->getId());
        try {
            return $work();
        } finally {
            $this->auditContext->setActorUserId($previous);
        }
    }

    #[\Override]
    public function recordCreation(string $action, array $metadata, string $entityClass, string $entityId, array $values): void
    {
        $actorId = $this->auditContext->getActorUserId();

        $this->entityManager->persist(new AuditEntry(
            $this->clock->now(),
            $this->auditContext->ensureRequestId(static fn (): string => Uuid::v7()->toRfc4122()),
            null === $actorId ? null : $this->entityManager->getReference(User::class, $actorId),
            $this->auditContext->getOrigin() ?? AuditContext::ORIGIN_CLI,
            'create',
            $entityClass,
            $entityId,
            array_map(static fn (mixed $value): array => ['old' => null, 'new' => $value], $values),
            ['intent' => $action, 'intent_metadata' => $metadata, ...$this->auditContext->requestMetadata()],
            $this->auditContext->getSessionRef(),
        ));
    }
}
