<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Publishing;

use App\Notification\Application\Contract\GroupedNotificationWriterInterface;
use App\Notification\Application\Contract\NotificationPreferenceStoreInterface;
use App\Notification\Application\Contract\NotificationPublisherInterface;
use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Inbox\NotificationVisibility;
use App\Notification\Application\Inbox\NotificationVisibilityResolver;
use App\Notification\Application\Preference\NotificationChannelResolver;
use App\Notification\Application\Publishing\NotificationRequest;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Notification\Infrastructure\Delivery\NotificationDeliveryQueue;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Stores notifications with plain DBAL statements (ADR 016, "Delivery semantics").
 *
 * Per recipient, one transaction claims the deduplication key, inserts the entry (visible in the inbox
 * if in-app is resolved), one delivery per external channel with its DeliverNotificationMessage, and
 * updates the recipient state. Messenger stores messages on the same connection, so the entry, its
 * deliveries and their jobs are committed together. A duplicate creates nothing but resumes the
 * instance's deliveries that are still pending after a grace period. Inside an open transaction of the caller it runs as a savepoint. DBAL is used
 * instead of the entity manager so that publishing never flushes pending changes of the caller.
 * Grouped entries (GroupedNotificationWriterInterface) use the same insert, without deduplication.
 *
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for NotificationPublisherInterface.
 */
#[AsAlias(NotificationPublisherInterface::class)]
#[AsAlias(GroupedNotificationWriterInterface::class)]
final readonly class DbalNotificationPublisher implements NotificationPublisherInterface, GroupedNotificationWriterInterface
{
    /**
     * How long a toast may be claimed by an active browser context.
     */
    public const string TOAST_WINDOW = 'PT5M';

    /**
     * Pending deliveries older than this are dispatched again when the same key is published again.
     */
    public const string DELIVERY_GRACE_PERIOD = 'PT5M';

    /**
     * Channels delivered by a job instead of being part of the stored entry.
     *
     * @var list<NotificationChannel>
     */
    public const array EXTERNAL_CHANNELS = [NotificationChannel::Email];

    public function __construct(
        private Connection $connection,
        private NotificationRegistry $registry,
        private NotificationChannelResolver $channelResolver,
        private NotificationPreferenceStoreInterface $preferences,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private NotificationDeliveryQueue $deliveryQueue,
        private NotificationVisibilityResolver $visibilityResolver,
        private UserRepository $userRepository,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    #[\Override]
    public function publish(NotificationRequest $request): void
    {
        $definition = $this->registry->get($request->type);
        $this->assertValid($request, $definition);

        foreach (array_values(array_unique($request->recipientUserIds)) as $recipientId) {
            try {
                $this->publishForRecipient($request, $definition, $recipientId);
            } catch (\Throwable $exception) {
                $this->metrics?->count(MetricCatalog::NOTIFICATION_PUBLISH_FAILED);
                $this->logger->error('notification.publish_failed', [
                    'type' => $request->type,
                    'recipient_id' => $recipientId,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    #[\Override]
    public function create(NotificationRequest $request): ?int
    {
        $definition = $this->registry->get($request->type);
        $this->assertValid($request, $definition);

        if ([NotificationChannel::InApp] !== $definition->availableChannels) {
            throw new \InvalidArgumentException(sprintf('Grouped notification "%s" must offer the in-app channel only.', $request->type));
        }

        $recipientIds = array_values(array_unique($request->recipientUserIds));
        if (1 !== \count($recipientIds)) {
            throw new \InvalidArgumentException(sprintf('Grouped notification "%s" needs exactly one recipient.', $request->type));
        }

        $recipientId = $recipientIds[0];
        $channels = $this->channelResolver->resolve($definition, $this->preferences->overridesFor($recipientId, $definition));
        if (!$channels->has(NotificationChannel::InApp)) {
            return null;
        }

        $now = $this->clock->now();

        return $this->connection->transactional(function (Connection $connection) use ($request, $definition, $recipientId, $now): int {
            $notificationId = $this->insertNotification($connection, $request, $definition, $recipientId, $now, true, null);
            $this->bumpRecipientState($connection, $recipientId, $now);

            return $notificationId;
        });
    }

    #[\Override]
    public function isEnabledFor(string $type, int $recipientId): bool
    {
        $definition = $this->registry->get($type);

        return $this->channelResolver
            ->resolve($definition, $this->preferences->overridesFor($recipientId, $definition))
            ->has(NotificationChannel::InApp);
    }

    #[\Override]
    public function replace(int $notificationId, array $parameters, ?\DateTimeImmutable $moveTo = null): bool
    {
        return $this->connection->transactional(function (Connection $connection) use ($notificationId, $parameters, $moveTo): bool {
            $recipientId = $connection->fetchOne(
                <<<'SQL'
                    UPDATE notification
                    SET parameters = :parameters,
                        created_at = COALESCE(CAST(:move_to AS TIMESTAMP(0)), created_at)
                    WHERE id = :id AND read_at IS NULL AND removed_at IS NULL AND in_app_visible = true
                    RETURNING recipient_id
                    SQL,
                ['parameters' => $parameters, 'move_to' => $moveTo, 'id' => $notificationId],
                ['parameters' => Types::JSON, 'move_to' => Types::DATETIME_IMMUTABLE],
            );

            if (false === $recipientId) {
                return false;
            }

            $this->changeRecipientState($connection, (int) $recipientId, 0);

            return true;
        });
    }

    #[\Override]
    public function withdraw(int $notificationId): bool
    {
        return $this->connection->transactional(function (Connection $connection) use ($notificationId): bool {
            $recipientId = $connection->fetchOne(
                <<<'SQL'
                    UPDATE notification
                    SET removed_at = :now
                    WHERE id = :id AND read_at IS NULL AND removed_at IS NULL AND in_app_visible = true
                    RETURNING recipient_id
                    SQL,
                ['now' => $this->clock->now(), 'id' => $notificationId],
                ['now' => Types::DATETIME_IMMUTABLE],
            );

            if (false === $recipientId) {
                return false;
            }

            $this->changeRecipientState($connection, (int) $recipientId, -1);

            return true;
        });
    }

    private function assertValid(NotificationRequest $request, NotificationDefinition $definition): void
    {
        if ('' === trim($request->deduplicationKey)) {
            throw new \InvalidArgumentException(sprintf('Notification "%s" needs a deduplication key.', $request->type));
        }

        if (NotificationAccessScope::Hospital === $definition->accessScope && null === $request->scopeReferenceId) {
            throw new \InvalidArgumentException(sprintf('Notification "%s" is hospital-scoped and needs a scope reference.', $request->type));
        }

        foreach ($request->recipientUserIds as $recipientId) {
            if ($recipientId < 1) {
                throw new \InvalidArgumentException(sprintf('Notification "%s" has an invalid recipient id %d.', $request->type, $recipientId));
            }
        }
    }

    private function publishForRecipient(NotificationRequest $request, NotificationDefinition $definition, int $recipientId): void
    {
        $channels = $this->channelResolver->resolve($definition, $this->preferences->overridesFor($recipientId, $definition));

        $inApp = $channels->has(NotificationChannel::InApp);
        $external = array_values(array_filter(self::EXTERNAL_CHANNELS, $channels->has(...)));

        // An email carries the content as it is now; without access it must not be planned at all. The
        // inbox entry is still stored and shown redacted or hidden like any entry after a revocation.
        if ([] !== $external && !$this->mayReceiveContent($request, $definition, $recipientId)) {
            $this->logger->info('notification.external_channels_skipped', ['type' => $request->type, 'recipient_id' => $recipientId]);
            $external = [];
        }

        if (!$inApp && [] === $external) {
            return;
        }

        $now = $this->clock->now();

        $this->connection->transactional(function (Connection $connection) use ($request, $definition, $recipientId, $channels, $inApp, $external, $now): void {
            $deduplicationId = $this->claimDeduplicationKey($connection, $recipientId, $request->deduplicationKey, $now->add($definition->deduplicationInterval()), $now);
            if (null === $deduplicationId) {
                // A duplicate never creates anything, but it resumes deliveries that were never handed on.
                $this->deliveryQueue->redispatchPendingForKey($connection, $recipientId, $request->deduplicationKey, $now->sub(new \DateInterval(self::DELIVERY_GRACE_PERIOD)));

                return;
            }

            $toastPendingUntil = $inApp && $channels->has(NotificationChannel::Toast) ? $now->add(new \DateInterval(self::TOAST_WINDOW)) : null;
            $notificationId = $this->insertNotification($connection, $request, $definition, $recipientId, $now, $inApp, $toastPendingUntil);

            $connection->executeStatement(
                'UPDATE notification_deduplication SET notification_id = :notification WHERE id = :id',
                ['notification' => $notificationId, 'id' => $deduplicationId],
            );

            foreach ($external as $channel) {
                $this->deliveryQueue->dispatch($this->insertDelivery($connection, $notificationId, $channel, $now));
            }

            if ($inApp) {
                $this->bumpRecipientState($connection, $recipientId, $now);
            }
        });
    }

    /**
     * Claims a new key or takes over an expired one. Returns null while an unexpired holder exists.
     */
    private function claimDeduplicationKey(
        Connection $connection,
        int $recipientId,
        string $key,
        \DateTimeImmutable $expiresAt,
        \DateTimeImmutable $now,
    ): ?int {
        $id = $connection->fetchOne(
            <<<'SQL'
                INSERT INTO notification_deduplication (recipient_id, deduplication_key, expires_at, notification_id)
                VALUES (:recipient, :key, :expires_at, NULL)
                ON CONFLICT (recipient_id, deduplication_key) DO UPDATE
                    SET expires_at = EXCLUDED.expires_at, notification_id = NULL
                    WHERE notification_deduplication.expires_at < :now
                RETURNING id
                SQL,
            ['recipient' => $recipientId, 'key' => $key, 'expires_at' => $expiresAt, 'now' => $now],
            ['expires_at' => Types::DATETIME_IMMUTABLE, 'now' => Types::DATETIME_IMMUTABLE],
        );

        return false === $id ? null : (int) $id;
    }

    private function insertNotification(
        Connection $connection,
        NotificationRequest $request,
        NotificationDefinition $definition,
        int $recipientId,
        \DateTimeImmutable $now,
        bool $inAppVisible,
        ?\DateTimeImmutable $toastPendingUntil,
    ): int {
        return (int) $connection->fetchOne(
            <<<'SQL'
                INSERT INTO notification (
                    recipient_id, type, category, priority, translation_domain, title_key, message_key,
                    parameters, action_route, action_parameters, access_scope, scope_reference_id, required_role,
                    metadata, in_app_visible, created_at, toast_pending_until
                ) VALUES (
                    :recipient, :type, :category, :priority, :translation_domain, :title_key, :message_key,
                    :parameters, :action_route, :action_parameters, :access_scope, :scope_reference_id, :required_role,
                    :metadata, :in_app_visible, :created_at, :toast_pending_until
                )
                RETURNING id
                SQL,
            [
                'recipient' => $recipientId,
                'type' => $definition->type,
                'category' => $definition->category->value,
                'priority' => $definition->priority->value,
                'translation_domain' => $definition->translationDomain,
                'title_key' => $definition->titleKey(),
                'message_key' => $definition->messageKey(),
                'parameters' => $request->parameters,
                'action_route' => $request->action?->route,
                'action_parameters' => $request->action->routeParameters ?? [],
                'access_scope' => $definition->accessScope->value,
                'scope_reference_id' => $request->scopeReferenceId,
                'required_role' => $definition->requiredRole,
                'metadata' => $request->metadata,
                'in_app_visible' => $inAppVisible,
                'created_at' => $now,
                'toast_pending_until' => $toastPendingUntil,
            ],
            [
                'parameters' => Types::JSON,
                'action_parameters' => Types::JSON,
                'metadata' => Types::JSON,
                'in_app_visible' => Types::BOOLEAN,
                'created_at' => Types::DATETIME_IMMUTABLE,
                'toast_pending_until' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }

    /**
     * The recipient's permissions at publication time (ADR 016): hospital and role scope must be visible,
     * the same rule the inbox applies when rendering.
     */
    private function mayReceiveContent(NotificationRequest $request, NotificationDefinition $definition, int $recipientId): bool
    {
        if (NotificationAccessScope::None === $definition->accessScope) {
            return true;
        }

        $recipient = $this->userRepository->find($recipientId);
        if (!$recipient instanceof User) {
            return false;
        }

        return NotificationVisibility::Visible === $this->visibilityResolver->visibilityOf(
            $recipient,
            $definition->accessScope,
            $request->scopeReferenceId,
            $definition->requiredRole,
        );
    }

    private function insertDelivery(Connection $connection, int $notificationId, NotificationChannel $channel, \DateTimeImmutable $now): int
    {
        return (int) $connection->fetchOne(
            <<<'SQL'
                INSERT INTO notification_delivery (notification_id, channel, status, attempt_count, created_at, status_changed_at)
                VALUES (:notification, :channel, 'pending', 0, :now, :now)
                RETURNING id
                SQL,
            ['notification' => $notificationId, 'channel' => $channel->value, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function bumpRecipientState(Connection $connection, int $recipientId, \DateTimeImmutable $now): void
    {
        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO notification_recipient_state (user_id, version, unread_count, updated_at)
                VALUES (:user, 1, 1, :now)
                ON CONFLICT (user_id) DO UPDATE
                    SET version = notification_recipient_state.version + 1,
                        unread_count = notification_recipient_state.unread_count + 1,
                        updated_at = EXCLUDED.updated_at
                SQL,
            ['user' => $recipientId, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }

    /** A new version makes open dropdowns reload, also when the unread count stays the same. */
    #[\Override]
    public function redactPerson(string $type, int $personId, array $parameters): int
    {
        return $this->connection->transactional(function (Connection $connection) use ($type, $personId, $parameters): int {
            $recipients = $connection->fetchFirstColumn(
                <<<'SQL'
                    UPDATE notification
                    SET parameters = CAST(CAST(parameters AS JSONB) || CAST(:parameters AS JSONB) AS JSON)
                    WHERE type = :type AND parameters->>'actorIds' LIKE :person
                    RETURNING recipient_id
                    SQL,
                ['parameters' => $parameters, 'type' => $type, 'person' => '%,'.$personId.',%'],
                ['parameters' => Types::JSON],
            );

            foreach (array_unique(array_map(intval(...), $recipients)) as $recipientId) {
                $this->changeRecipientState($connection, $recipientId, 0);
            }

            return \count($recipients);
        });
    }

    private function changeRecipientState(Connection $connection, int $recipientId, int $unreadDelta): void
    {
        $connection->executeStatement(
            <<<'SQL'
                UPDATE notification_recipient_state
                SET version = version + 1,
                    unread_count = GREATEST(unread_count + :delta, 0),
                    updated_at = :now
                WHERE user_id = :recipient
                SQL,
            ['delta' => $unreadDelta, 'now' => $this->clock->now(), 'recipient' => $recipientId],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }
}
