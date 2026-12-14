<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Infrastructure\Audit\Retention;

use App\Shared\Application\Audit\Message\EraseExpiredAuditConnectionDataMessage;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * IP address and user agent leave audit entries after 90 days (#1573, decision D10); everything else stays.
 *
 * "Now" is 2026-12-10 12:00, so the cutoff is 2026-09-11 12:00.
 */
final class EraseExpiredAuditConnectionDataTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const array CONNECTION = ['clientIp' => '192.0.2.10', 'userAgent' => 'Example Browser 1.0'];

    public function testOnlyEntriesOlderThanNinetyDaysLoseIpAddressAndUserAgent(): void
    {
        self::mockTime('2026-12-10 12:00:00');
        $old = $this->entry('2026-09-11 11:59:59', [...self::CONNECTION, 'route' => 'app_import_new', 'intent' => 'import.created']);
        $oldIpOnly = $this->entry('2026-08-01 08:00:00', ['clientIp' => '192.0.2.11']);
        $boundary = $this->entry('2026-09-11 12:00:00', self::CONNECTION);
        $recent = $this->entry('2026-12-01 09:00:00', self::CONNECTION);
        $withoutMetadata = $this->entry('2026-01-01 00:00:00', null);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EraseExpiredAuditConnectionDataMessage());

        self::assertSame(
            [
                $old => ['intent' => 'import.created', 'route' => 'app_import_new'],
                $oldIpOnly => [],
                $boundary => self::CONNECTION,
                $recent => self::CONNECTION,
                $withoutMetadata => null,
            ],
            $this->metadata(),
        );
        self::assertSame(5, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM audit_log'), 'no entry is deleted');
        self::assertSame(
            ['update', 'App\Example\Thing', '7', '{"name":{"old":"A","new":"B"}}'],
            array_values((array) $this->connection()->fetchAssociative('SELECT action, entity_class, entity_id, changes FROM audit_log WHERE id = ?', [$old])),
            'action, entity and field changes stay',
        );
    }

    public function testALongBacklogIsClearedInBatches(): void
    {
        foreach (['2026-01-01', '2026-02-01', '2026-03-01'] as $day) {
            $this->entry($day.' 10:00:00', self::CONNECTION);
        }

        $eraser = self::getContainer()->get(AuditPersonalValueEraser::class);
        self::assertInstanceOf(AuditPersonalValueEraser::class, $eraser);

        self::assertSame(3, $eraser->eraseConnectionMetadataBefore(new \DateTimeImmutable('2026-06-01 00:00:00'), 2));
        self::assertSame(0, $eraser->eraseConnectionMetadataBefore(new \DateTimeImmutable('2026-06-01 00:00:00'), 2), 'a second run finds nothing');
    }

    /**
     * @param array<string, string>|null $metadata
     */
    private function entry(string $occurredAt, ?array $metadata): int
    {
        return (int) $this->connection()->fetchOne(
            "INSERT INTO audit_log (occurred_at, request_id, actor_id, origin, action, entity_class, entity_id, changes, metadata)
             VALUES (:at, 'req', NULL, 'http', 'update', 'App\\Example\\Thing', '7', :changes, :metadata) RETURNING id",
            ['at' => $occurredAt, 'changes' => '{"name":{"old":"A","new":"B"}}', 'metadata' => null === $metadata ? null : json_encode($metadata, \JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * @return array<int, array<string, mixed>|null>
     */
    private function metadata(): array
    {
        $metadata = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT id, metadata FROM audit_log ORDER BY id') as $row) {
            $value = null === $row['metadata'] ? null : json_decode((string) $row['metadata'], true, flags: \JSON_THROW_ON_ERROR);
            if (\is_array($value)) {
                ksort($value);
            }
            $metadata[(int) $row['id']] = $value;
        }

        return $metadata;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
