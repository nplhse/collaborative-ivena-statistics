<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Infrastructure\Notification;

use App\Content\Domain\Enum\ReactionTargetType;
use App\Content\Infrastructure\Notification\ReactionNotificationParameters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How a group of reactions becomes the parameters of its entry. Grouping itself (own reactions, disabled users, read
 * groups) is covered by the integration test {@see \App\Tests\Content\Integration\Infrastructure\Notification\ReactionNotificationsTest}.
 */
final class ReactionNotificationParametersTest extends TestCase
{
    public function testBuildsAllParametersOfAGroup(): void
    {
        $parameters = ReactionNotificationParameters::of(
            ReactionTargetType::Post,
            'Launch',
            12,
            ['like' => 7, 'love' => 3, 'hooray' => 2],
            [['id' => 41, 'name' => 'Dana'], ['id' => 17, 'name' => 'Cem']],
        );

        self::assertSame([
            'targetType' => 'post',
            'title' => 'Launch',
            'count' => 12,
            'breakdown' => '👍 7 ❤️ 3 🎉 2',
            'actors' => 'many',
            'firstActor' => 'Dana',
            'secondActor' => 'Cem',
            'others' => 10,
            'actorIds' => ',41,17,',
        ], $parameters);
    }

    public function testTheBreakdownFollowsThePickerOrder(): void
    {
        $parameters = ReactionNotificationParameters::of(
            ReactionTargetType::Post,
            'Launch',
            4,
            ['thinking' => 1, 'funny' => 1, 'rocket' => 1, 'like' => 1],
            [],
        );

        self::assertSame('👍 1 🚀 1 😄 1 🤔 1', $parameters['breakdown']);
    }

    /**
     * @param list<array{id: int, name: string}> $actors
     */
    #[DataProvider('groupSizes')]
    public function testNamesUpToTwoPeopleAndCountsTheOthers(int $count, array $actors, string $mode, ?string $second, int $others): void
    {
        $parameters = ReactionNotificationParameters::of(ReactionTargetType::Post, 'Launch', $count, ['like' => $count], $actors);

        self::assertSame([$mode, $second, $others], [$parameters['actors'], $parameters['secondActor'], $parameters['others']]);
    }

    /**
     * @return iterable<string, array{int, list<array{id: int, name: string}>, string, ?string, int}>
     */
    public static function groupSizes(): iterable
    {
        $anna = ['id' => 1, 'name' => 'Anna'];
        $ben = ['id' => 2, 'name' => 'Ben'];

        yield 'one person' => [1, [$anna], 'one', null, 0];
        yield 'two people' => [2, [$ben, $anna], 'two', 'Anna', 0];
        yield 'three people' => [3, [$ben, $anna], 'many', 'Anna', 1];
        yield 'four people' => [4, [$ben, $anna], 'many', 'Anna', 2];
    }

    public function testATargetWithoutTitleGetsAnEmptyTitle(): void
    {
        $parameters = ReactionNotificationParameters::of(ReactionTargetType::Activity, null, 1, ['hooray' => 1], [['id' => 5, 'name' => 'Anna']]);

        self::assertSame(['activity', ''], [$parameters['targetType'], $parameters['title']]);
    }

    public function testAGroupWithoutNamedPeopleHasNoActorIds(): void
    {
        $parameters = ReactionNotificationParameters::of(ReactionTargetType::Comment, 'Blog post', 1, ['like' => 1], []);

        self::assertSame([null, null, ',,'], [$parameters['firstActor'], $parameters['secondActor'], $parameters['actorIds']]);
    }
}
