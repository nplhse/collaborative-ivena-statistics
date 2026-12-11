<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Metrics;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricDefinition as M;

/**
 * Every operational metric the application sends to Sentry (#974), with its closed attribute values. Alerts and the
 * dashboard in Sentry rely on these names; docs/05-operations/observability-sentry.md#metrics lists them.
 *
 * Attributes never carry an id (user, hospital, import, object), a name, a URL or free text. Where the values are
 * names defined in code (job names, rate limiters, spam reasons), they are checked as code identifiers instead of a
 * list, so a new job does not need an entry here.
 */
final class MetricCatalog
{
    // Background job runs (job_run, ADR 018/019): every run of every job.
    public const string JOB_RUNS = 'job.runs';
    public const string JOB_RUN_DURATION = 'job.run.duration';

    // Imports (#974 B).
    public const string IMPORT_ROWS = 'import.rows';
    public const string IMPORT_REJECTED_ROWS = 'import.rejected_rows';
    public const string IMPORT_RETRIES_EXHAUSTED = 'import.retries_exhausted';

    // Messenger (#974 B): background work.
    public const string MESSENGER_DISPATCHED = 'messenger.dispatched';
    public const string MESSENGER_MESSAGES = 'messenger.messages';
    public const string MESSENGER_HANDLING_DURATION = 'messenger.handling.duration';
    public const string MESSENGER_QUEUE_PENDING = 'messenger.queue.pending';
    public const string MESSENGER_QUEUE_OLDEST_PENDING_AGE = 'messenger.queue.oldest_pending_age';

    // Notifications and mail (#974 B).
    public const string NOTIFICATION_PUBLISH_FAILED = 'notification.publish_failed';
    public const string NOTIFICATION_DELIVERY_FAILED = 'notification.delivery_failed';
    public const string MAIL_SENT = 'mail.sent';
    public const string MAIL_FAILED = 'mail.failed';

    // Protective mechanisms (#974 C): never a username, email address or whether an account exists.
    public const string SECURITY_LOGIN_FAILED = 'security.login_failed';
    public const string SECURITY_RATE_LIMITED = 'security.rate_limited';
    public const string FEEDBACK_SPAM = 'feedback.spam';

    public const array JOB_STATUSES = [
        'succeeded', 'skipped', 'failed', 'abandoned', 'retrying', 'completed', 'partial', 'superseded',
    ];
    public const array IMPORT_KINDS = ['allocation', 'closure', 'encounter'];
    public const array IMPORT_ROW_RESULTS = ['accepted', 'rejected', 'deduplicated'];
    /** Bounded reject categories: the error codes of ImportException, validation failures and unknown row types. */
    public const array IMPORT_REJECT_REASONS = [
        'validation', 'row_type_unknown', 'invalid_date', 'ref_not_found', 'invalid_enum', 'grouped_list_mismatch',
        'interval_order', 'duration_mismatch', 'unknown_facility_kind', 'unknown_reason', 'unknown_care_level',
        'hospital_mismatch', 'hospital_conflict',
    ];
    public const array MESSENGER_TRANSPORTS = [
        'async_priority_high', 'async_priority_low', 'async_mail', 'scheduler_default', 'failed', 'sync',
    ];
    public const array MESSENGER_RESULTS = ['handled', 'retrying', 'failed'];
    public const array NOTIFICATION_DELIVERY_FAILURES = ['recipient_unavailable', 'transport_failed', 'delivery_job_failed'];
    public const array LOGIN_FAILURE_REASONS = ['invalid_credentials', 'throttled', 'locked', 'other'];
    public const array FEEDBACK_SPAM_DECISIONS = ['rejected', 'quarantined'];

    /** @var array<string, M>|null */
    private static ?array $definitions = null;

    public static function find(string $name): ?M
    {
        return self::all()[$name] ?? null;
    }

    /**
     * @return array<string, M>
     */
    public static function all(): array
    {
        $job = ['job' => M::CODE_IDENTIFIER, 'status' => self::JOB_STATUSES];
        $transport = ['transport' => self::MESSENGER_TRANSPORTS];

        return self::$definitions ??= self::index([
            new M(self::JOB_RUNS, M::COUNTER, $job),
            new M(self::JOB_RUN_DURATION, M::DISTRIBUTION, $job, M::UNIT_MILLISECOND),
            new M(self::IMPORT_ROWS, M::COUNTER, ['kind' => self::IMPORT_KINDS, 'result' => self::IMPORT_ROW_RESULTS]),
            new M(self::IMPORT_REJECTED_ROWS, M::COUNTER, ['kind' => self::IMPORT_KINDS, 'reason' => self::IMPORT_REJECT_REASONS]),
            new M(self::IMPORT_RETRIES_EXHAUSTED, M::COUNTER, ['kind' => self::IMPORT_KINDS]),
            new M(self::MESSENGER_DISPATCHED, M::COUNTER, $transport),
            new M(self::MESSENGER_MESSAGES, M::COUNTER, [...$transport, 'result' => self::MESSENGER_RESULTS]),
            new M(self::MESSENGER_HANDLING_DURATION, M::DISTRIBUTION, $transport, M::UNIT_MILLISECOND),
            new M(self::MESSENGER_QUEUE_PENDING, M::DISTRIBUTION),
            new M(self::MESSENGER_QUEUE_OLDEST_PENDING_AGE, M::DISTRIBUTION, [], M::UNIT_SECOND),
            new M(self::NOTIFICATION_PUBLISH_FAILED, M::COUNTER),
            new M(self::NOTIFICATION_DELIVERY_FAILED, M::COUNTER, ['reason' => self::NOTIFICATION_DELIVERY_FAILURES]),
            new M(self::MAIL_SENT, M::COUNTER),
            new M(self::MAIL_FAILED, M::COUNTER),
            new M(self::SECURITY_LOGIN_FAILED, M::COUNTER, ['reason' => self::LOGIN_FAILURE_REASONS]),
            new M(self::SECURITY_RATE_LIMITED, M::COUNTER, ['limiter' => M::CODE_IDENTIFIER]),
            new M(self::FEEDBACK_SPAM, M::COUNTER, ['decision' => self::FEEDBACK_SPAM_DECISIONS, 'reason' => M::CODE_IDENTIFIER]),
        ]);
    }

    /**
     * @param list<M> $definitions
     *
     * @return array<string, M>
     */
    private static function index(array $definitions): array
    {
        $indexed = [];
        foreach ($definitions as $definition) {
            $indexed[$definition->name] = $definition;
        }

        return $indexed;
    }
}
