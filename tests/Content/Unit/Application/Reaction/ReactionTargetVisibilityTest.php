<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Application\Reaction;

use App\Content\Application\Contract\ReactionTargetProviderInterface;
use App\Content\Application\Reaction\ReactionTarget;
use App\Content\Application\Reaction\ReactionTargetRegistry;
use App\Content\Application\Reaction\ReactionTargetVisibility;
use App\Content\Domain\Enum\ReactionTargetType;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Which requested reaction targets get a bar and which placeholders are removed (#1844). That the streams carry them
 * is checked over HTTP in `ReactionControllerTest::testInvisibleAndUnknownTargetsRemoveTheirPlaceholders`.
 *
 * Providers: posts 1 and 3 are visible, comment 6 is visible; there is no provider for activities.
 */
#[CoversClass(ReactionTargetVisibility::class)]
final class ReactionTargetVisibilityTest extends TestCase
{
    /** @var list<array{string, list<int>, ?User}> type, ids and viewer per provider call */
    private array $calls = [];

    public function testSplitsTheTargetsInTheRequestedOrder(): void
    {
        $requested = $this->targets('post:3', 'comment:5', 'post:1', 'comment:6', 'post:2');

        $split = $this->visibility()->split($requested, null);

        self::assertSame(['post:3', 'post:1', 'comment:6'], $this->keys($split->visible));
        self::assertSame(['comment:5', 'post:2'], $this->keys($split->hidden));
    }

    public function testTargetsOfATypeWithoutProviderAreHidden(): void
    {
        $requested = $this->targets('activity:4', 'post:1');

        $split = $this->visibility()->split($requested, null);

        self::assertSame(['post:1'], $this->keys($split->visible));
        self::assertSame(['activity:4'], $this->keys($split->hidden));
    }

    public function testEachProviderIsAskedOnceWithTheIdsOfItsTypeAndTheViewer(): void
    {
        $viewer = new User()->setUsername('alice');

        $this->visibility()->split($this->targets('post:3', 'comment:5', 'post:1'), $viewer);

        self::assertSame([['post', [3, 1], $viewer], ['comment', [5], $viewer]], $this->calls);
    }

    public function testNothingRequestedAsksNoProvider(): void
    {
        $split = $this->visibility()->split([], null);

        self::assertSame([[], []], [$split->visible, $split->hidden]);
        self::assertSame([], $this->calls);
    }

    private function visibility(): ReactionTargetVisibility
    {
        return new ReactionTargetVisibility(new ReactionTargetRegistry([
            $this->provider(ReactionTargetType::Post, [1, 3]),
            $this->provider(ReactionTargetType::Comment, [6]),
        ]));
    }

    /**
     * @param list<int> $visibleIds
     */
    private function provider(ReactionTargetType $type, array $visibleIds): ReactionTargetProviderInterface
    {
        $provider = $this->createStub(ReactionTargetProviderInterface::class);
        $provider->method('targetType')->willReturn($type);
        $provider->method('visibleIds')->willReturnCallback(function (array $ids, ?User $viewer) use ($type, $visibleIds): array {
            $this->calls[] = [$type->value, $ids, $viewer];

            // The provider answers in its own order, not in the requested one.
            return array_values(array_intersect($visibleIds, $ids));
        });

        return $provider;
    }

    /**
     * @return list<ReactionTarget>
     */
    private function targets(string ...$keys): array
    {
        return array_map(static fn (string $key): ReactionTarget => ReactionTarget::fromString($key) ?? throw new \InvalidArgumentException($key), array_values($keys));
    }

    /**
     * @param list<ReactionTarget> $targets
     *
     * @return list<string>
     */
    private function keys(array $targets): array
    {
        return array_map(static fn (ReactionTarget $target): string => $target->key(), $targets);
    }
}
