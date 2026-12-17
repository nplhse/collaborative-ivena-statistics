<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Query;

use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\Infrastructure\Query\NotificationSubjectResolver;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Notifications reference the account they are about (ADR 052, section 10): the name is read when they are shown.
 */
#[CoversClass(NotificationSubjectResolver::class)]
final class NotificationSubjectResolverTest extends DatabaseKernelTestCase
{
    public function testARenamedAccountShowsItsCurrentName(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $alice->setUsername('alice-m');
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $resolved = $this->resolver()->resolve([$this->entry(['subjectUserId' => $alice->getId(), 'hospitalName' => 'H'])]);

        self::assertSame(['subjectUserId' => $alice->getId(), 'hospitalName' => 'H', 'username' => 'alice-m'], $resolved[0]->parameters);
    }

    public function testARemovedAccountShowsDeletedUserInTheGivenLanguage(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        self::getContainer()->get(AccountRemover::class)->remove($alice, AccountRemovalTrigger::Admin, $admin);

        $english = $this->resolver()->resolve([$this->entry(['subjectUserId' => $alice->getId()])], 'en');
        $german = $this->resolver()->resolve([$this->entry(['subjectUserId' => $alice->getId()])], 'de');

        self::assertSame('Deleted user', $english[0]->parameters['username']);
        self::assertSame('Gelöschter Benutzer', $german[0]->parameters['username']);
    }

    public function testEntriesWithoutAnAccountIdKeepTheirStoredName(): void
    {
        $legacy = $this->entry(['username' => 'stored-name', 'generation' => 2]);

        $resolved = $this->resolver()->resolve([$legacy]);

        self::assertSame($legacy, $resolved[0]);
    }

    public function testAMixedListResolvesOnlyTheEntriesWithAnAccountId(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $legacy = $this->entry(['username' => 'stored-name']);

        $resolved = $this->resolver()->resolve([$legacy, $this->entry(['subjectUserId' => $alice->getId()])]);

        self::assertSame($legacy, $resolved[0]);
        self::assertSame('alice', $resolved[1]->parameters['username']);
    }

    /**
     * @param array<string, scalar|null> $parameters
     */
    private function entry(array $parameters): InboxEntry
    {
        return new InboxEntry(
            id: 1,
            type: 'test.email',
            translationDomain: 'notification',
            titleKey: 'title',
            messageKey: 'message',
            parameters: $parameters,
            actionRoute: null,
            actionParameters: [],
            accessScope: NotificationAccessScope::None,
            scopeReferenceId: null,
            requiredRole: null,
            createdAt: new \DateTimeImmutable('2026-12-01 10:00:00'),
            readAt: null,
        );
    }

    private function resolver(): NotificationSubjectResolver
    {
        return self::getContainer()->get(NotificationSubjectResolver::class);
    }
}
