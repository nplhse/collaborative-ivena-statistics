<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Audit;

use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\PluginAudit;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PluginAuditTest extends TestCase
{
    private AuditContext $context;

    private PluginAudit $audit;

    #[\Override]
    protected function setUp(): void
    {
        $this->context = new AuditContext();
        $this->audit = new PluginAudit($this->context, self::createStub(EntityManagerInterface::class), new MockClock());
    }

    public function testTheActionIsRunningDuringTheWorkAndReturnsItsResult(): void
    {
        $running = $this->audit->run('plugin.saved', ['id' => 7], $this->context->getCurrentIntent(...));

        self::assertSame(['name' => 'plugin.saved', 'metadata' => ['id' => 7]], $running);
        self::assertNull($this->context->getCurrentIntent());
    }

    public function testTheActionEndsWhenTheWorkThrows(): void
    {
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willThrowException(new \RuntimeException('failed'));

        // try/catch instead of expectException: the context is checked afterwards.
        try {
            $this->audit->run('plugin.saved', [], $entityManager->flush(...));
            self::fail('The error must be rethrown.');
        } catch (\RuntimeException) {
        }

        self::assertNull($this->context->getCurrentIntent());
    }

    public function testEntriesAreAppendedToTheRunningActionOnly(): void
    {
        $running = $this->audit->run('outer', [], fn (): ?array => $this->audit->run('inner', ['id' => 7], function (): ?array {
            $this->audit->addToRunning('steps', ['step' => 'a']);
            $this->audit->addToRunning('steps', ['step' => 'b']);

            return $this->context->getCurrentIntent();
        }));

        self::assertSame(['name' => 'inner', 'metadata' => ['id' => 7, 'steps' => [['step' => 'a'], ['step' => 'b']]]], $running);
        self::assertNull($this->context->getCurrentIntent(), 'Both actions ended.');
    }

    public function testWithoutARunningActionNothingIsAdded(): void
    {
        $added = $this->audit->addToRunning('steps', ['step' => 'a']);

        self::assertFalse($added);
        self::assertNull($this->context->getCurrentIntent());
    }

    public function testThePreviousActorIsBackAfterActingAsAUser(): void
    {
        $user = self::createStub(User::class);
        $user->method('getId')->willReturn(5);
        $this->context->setActorUserId(1);

        $actor = $this->audit->actAs($user, $this->context->getActorUserId(...));

        self::assertSame(5, $actor);
        self::assertSame(1, $this->context->getActorUserId());
    }
}
