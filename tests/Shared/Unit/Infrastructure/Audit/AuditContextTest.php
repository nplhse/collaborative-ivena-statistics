<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Audit;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\State;
use App\Shared\Infrastructure\Audit\AuditContext;
use PHPUnit\Framework\TestCase;

final class AuditContextTest extends TestCase
{
    public function testHasNoIntentInitially(): void
    {
        $ctx = new AuditContext();

        $intent = $ctx->getCurrentIntent();

        self::assertNull($intent);
    }

    public function testBeginIntentMakesItTheCurrentIntent(): void
    {
        $ctx = new AuditContext();

        $ctx->beginIntent('a', ['k' => 1]);

        self::assertSame(['name' => 'a', 'metadata' => ['k' => 1]], $ctx->getCurrentIntent());
    }

    public function testNestedIntentBecomesTheCurrentIntent(): void
    {
        $ctx = new AuditContext();
        $ctx->beginIntent('a', ['k' => 1]);

        $ctx->beginIntent('b', []);

        self::assertSame('b', $ctx->getCurrentIntent()['name'] ?? null);
    }

    public function testEndingNestedIntentRestoresTheOuterIntent(): void
    {
        $ctx = new AuditContext();
        $ctx->beginIntent('a', ['k' => 1]);
        $ctx->beginIntent('b', []);

        $ctx->endIntent();

        self::assertSame('a', $ctx->getCurrentIntent()['name'] ?? null);
    }

    public function testEndingTheLastIntentLeavesNoIntent(): void
    {
        $ctx = new AuditContext();
        $ctx->beginIntent('a', ['k' => 1]);

        $ctx->endIntent();

        self::assertNull($ctx->getCurrentIntent());
    }

    public function testNoEntityAuditIsSuppressedInitially(): void
    {
        $ctx = new AuditContext();

        $suppressed = $ctx->isEntityAuditSuppressed(Allocation::class);

        self::assertFalse($suppressed);
    }

    public function testPushSuppressesOnlyTheListedClasses(): void
    {
        $ctx = new AuditContext();

        $ctx->pushSuppressedEntityAudit([Allocation::class]);

        self::assertTrue($ctx->isEntityAuditSuppressed(Allocation::class));
        self::assertFalse($ctx->isEntityAuditSuppressed(State::class));
    }

    public function testNestedPushKeepsTheOuterScope(): void
    {
        $ctx = new AuditContext();
        $ctx->pushSuppressedEntityAudit([Allocation::class]);

        $ctx->pushSuppressedEntityAudit([State::class]);

        self::assertTrue($ctx->isEntityAuditSuppressed(Allocation::class));
        self::assertTrue($ctx->isEntityAuditSuppressed(State::class));
    }

    public function testPopRemovesOnlyTheInnerScope(): void
    {
        $ctx = new AuditContext();
        $ctx->pushSuppressedEntityAudit([Allocation::class]);
        $ctx->pushSuppressedEntityAudit([State::class]);

        $ctx->popSuppressedEntityAudit();

        self::assertTrue($ctx->isEntityAuditSuppressed(Allocation::class));
        self::assertFalse($ctx->isEntityAuditSuppressed(State::class));
    }

    public function testPoppingTheLastScopeEndsTheSuppression(): void
    {
        $ctx = new AuditContext();
        $ctx->pushSuppressedEntityAudit([Allocation::class]);

        $ctx->popSuppressedEntityAudit();

        self::assertFalse($ctx->isEntityAuditSuppressed(Allocation::class));
    }

    public function testResetClearsAllState(): void
    {
        $ctx = new AuditContext();
        $ctx->setRequestId('rid');
        $ctx->setOrigin(AuditContext::ORIGIN_HTTP);
        $ctx->setActorUserId(42);
        $ctx->setClientIp('1.2.3.4');
        $ctx->setUserAgent('ua');
        $ctx->setUpstreamRequestId('upstream');
        $ctx->setSessionRef('0193a4b2-6f1e-4c55-9d3e-2a1b0c9d8e7f');
        $ctx->beginIntent('x', []);
        $ctx->pushSuppressedEntityAudit([Allocation::class]);

        $ctx->reset();

        self::assertNull($ctx->getRequestId());
        self::assertNull($ctx->getOrigin());
        self::assertNull($ctx->getActorUserId());
        self::assertSame([], $ctx->requestMetadata());
        self::assertNull($ctx->getUpstreamRequestId());
        self::assertNull($ctx->getSessionRef());
        self::assertNull($ctx->getCurrentIntent());
        self::assertFalse($ctx->isEntityAuditSuppressed(Allocation::class));
    }

    public function testRequestMetadataIsEmptyWithoutValues(): void
    {
        $ctx = new AuditContext();

        $metadata = $ctx->requestMetadata();

        self::assertSame([], $metadata);
    }

    public function testRequestMetadataContainsOnlyKnownValues(): void
    {
        $ctx = new AuditContext();
        $ctx->setClientIp('1.2.3.4');
        $ctx->setUserAgent('');
        $ctx->setUpstreamRequestId('proxy-42');

        $metadata = $ctx->requestMetadata();

        self::assertSame(['clientIp' => '1.2.3.4', 'upstreamRequestId' => 'proxy-42'], $metadata);
    }

    public function testEnsureRequestIdUsesTheGeneratorWithoutAnId(): void
    {
        $ctx = new AuditContext();

        $id = $ctx->ensureRequestId(static fn (): string => 'generated-once');

        self::assertSame('generated-once', $id);
    }

    public function testEnsureRequestIdKeepsAnExistingId(): void
    {
        $ctx = new AuditContext();
        $ctx->ensureRequestId(static fn (): string => 'generated-once');

        $id = $ctx->ensureRequestId(static fn (): string => 'ignored');

        self::assertSame('generated-once', $id);
    }
}
