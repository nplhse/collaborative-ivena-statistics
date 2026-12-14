<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Infrastructure\Audit\Messenger;

use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Messenger\ActorStamp;
use App\Shared\Infrastructure\Audit\Messenger\AuditMessengerMiddleware;
use App\Shared\Infrastructure\Audit\Messenger\RequestIdStamp;
use App\Shared\Infrastructure\Audit\Messenger\SessionRefStamp;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * The middleware loads the actor of a received message with the entity manager, so it runs with the container's
 * entity manager on the test database (no Doctrine doubles, ADR 009).
 */
final class AuditMessengerMiddlewareTest extends DatabaseKernelTestCase
{
    private const string REF = '0193a4b2-6f1e-4c55-9d3e-2a1b0c9d8e7f';

    public function testDispatchStampsTheRequestIdAndTheSessionReference(): void
    {
        self::bootKernel();
        $context = new AuditContext();
        $context->setRequestId('rid-1');
        $context->setSessionRef(self::REF);

        $envelope = $this->middleware($context)->handle(new Envelope(new \stdClass()), new StackMiddleware());

        self::assertSame(self::REF, $envelope->last(SessionRefStamp::class)?->getSessionRef());
        self::assertSame('rid-1', $envelope->last(RequestIdStamp::class)?->getRequestId());
    }

    public function testDispatchWithoutSessionReferenceAddsNoSessionStamp(): void
    {
        self::bootKernel();

        $envelope = $this->middleware(new AuditContext())->handle(new Envelope(new \stdClass()), new StackMiddleware());

        self::assertNull($envelope->last(SessionRefStamp::class));
    }

    public function testHandlingRestoresTheSessionReferenceAndResetsTheContextAfterwards(): void
    {
        self::bootKernel();
        $context = new AuditContext();
        $handler = new class($context) implements MiddlewareInterface {
            public ?string $seen = null;

            public function __construct(private readonly AuditContext $context)
            {
            }

            #[\Override]
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->seen = $this->context->getSessionRef();

                return $envelope;
            }
        };
        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('async'),
            new RequestIdStamp('rid-2'),
            new SessionRefStamp(self::REF),
        ]);

        $this->middleware($context)->handle($envelope, new StackMiddleware($handler));

        self::assertSame(self::REF, $handler->seen);
        self::assertNull($context->getSessionRef());
    }

    public function testHandlingSignsInTheActorForTheHandlerAndRestoresTheTokenAfterwards(): void
    {
        self::bootKernel();
        $actorId = UserFactory::createOne(['username' => 'alice'])->getId();
        $tokenStorage = new TokenStorage();
        $handler = new class($tokenStorage) implements MiddlewareInterface {
            public ?TokenInterface $seen = null;

            public function __construct(private readonly TokenStorage $tokenStorage)
            {
            }

            #[\Override]
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $this->seen = $this->tokenStorage->getToken();

                return $envelope;
            }
        };
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('async'), new ActorStamp($actorId)]);

        $this->middleware(new AuditContext(), $tokenStorage)->handle($envelope, new StackMiddleware($handler));

        self::assertSame('alice', $handler->seen?->getUserIdentifier());
        self::assertNull($tokenStorage->getToken());
    }

    private function middleware(AuditContext $context, TokenStorage $tokenStorage = new TokenStorage()): AuditMessengerMiddleware
    {
        return new AuditMessengerMiddleware($context, $tokenStorage, self::getContainer()->get(EntityManagerInterface::class));
    }
}
