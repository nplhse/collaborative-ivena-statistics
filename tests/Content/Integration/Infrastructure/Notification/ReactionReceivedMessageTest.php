<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure\Notification;

use App\Content\Domain\Enum\ReactionTargetType;
use App\Content\Infrastructure\Notification\ReactionNotificationParameters;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The entry text, rendered from the translation catalogue with the parameters the refresh job stores. Needs the
 * container for the translator only, not the database.
 */
final class ReactionReceivedMessageTest extends KernelTestCase
{
    /**
     * @param list<string> $names newest first
     */
    #[DataProvider('renderedMessages')]
    public function testTheMessageReadsNaturally(ReactionTargetType $targetType, array $names, string $locale, string $expected): void
    {
        $actors = array_map(static fn (string $name, int $id): array => ['id' => $id, 'name' => $name], $names, array_keys($names));
        $parameters = ReactionNotificationParameters::of($targetType, 'Launch', \count($names), ['like' => \count($names)], \array_slice($actors, 0, ReactionNotificationParameters::NAMED_ACTORS));

        self::assertSame($expected, $this->render($parameters, $locale));
    }

    /**
     * @return iterable<string, array{ReactionTargetType, list<string>, string, string}>
     */
    public static function renderedMessages(): iterable
    {
        $post = ReactionTargetType::Post;

        yield 'one, en' => [$post, ['Anna'], 'en', 'Anna reacted to your post “Launch”: 👍 1'];
        yield 'two, en' => [$post, ['Ben', 'Anna'], 'en', 'Ben and Anna reacted to your post “Launch”: 👍 2'];
        yield 'three, en' => [$post, ['Cem', 'Ben', 'Anna'], 'en', 'Cem, Ben and 1 other reacted to your post “Launch”: 👍 3'];
        yield 'four, en' => [$post, ['Dana', 'Cem', 'Ben', 'Anna'], 'en', 'Dana, Cem and 2 others reacted to your post “Launch”: 👍 4'];
        yield 'one, de' => [$post, ['Anna'], 'de', 'Anna hat auf Ihren Beitrag „Launch“ reagiert: 👍 1'];
        yield 'two, de' => [$post, ['Ben', 'Anna'], 'de', 'Ben und Anna haben auf Ihren Beitrag „Launch“ reagiert: 👍 2'];
        yield 'three, de' => [$post, ['Cem', 'Ben', 'Anna'], 'de', 'Cem, Ben und 1 weitere Person haben auf Ihren Beitrag „Launch“ reagiert: 👍 3'];
        yield 'four, de' => [$post, ['Dana', 'Cem', 'Ben', 'Anna'], 'de', 'Dana, Cem und 2 weitere haben auf Ihren Beitrag „Launch“ reagiert: 👍 4'];
        yield 'comment, en' => [ReactionTargetType::Comment, ['Anna'], 'en', 'Anna reacted to your comment on “Launch”: 👍 1'];
        yield 'comment, de' => [ReactionTargetType::Comment, ['Anna'], 'de', 'Anna hat auf Ihren Kommentar zu „Launch“ reagiert: 👍 1'];
        yield 'activity, en' => [ReactionTargetType::Activity, ['Anna'], 'en', 'Anna reacted to your entry in the activity feed: 👍 1'];
        yield 'activity, de' => [ReactionTargetType::Activity, ['Anna'], 'de', 'Anna hat auf Ihren Eintrag in der Aktivitätsübersicht reagiert: 👍 1'];
    }

    /**
     * After an account is deleted, the entry names nobody and only counts ({@see ReactionNotificationsTest}).
     */
    #[DataProvider('messagesWithoutNames')]
    public function testAnEntryWithoutNamesCountsThePeople(int $count, string $locale, string $expected): void
    {
        $parameters = ['actors' => 'none', 'firstActor' => null, 'secondActor' => null] + ReactionNotificationParameters::of(ReactionTargetType::Post, 'Read', $count, ['like' => $count], []);

        self::assertSame($expected, $this->render($parameters, $locale));
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function messagesWithoutNames(): iterable
    {
        yield 'one, en' => [1, 'en', 'One person reacted to your post “Read”: 👍 1'];
        yield 'two, en' => [2, 'en', '2 people reacted to your post “Read”: 👍 2'];
        yield 'one, de' => [1, 'de', 'Eine Person hat auf Ihren Beitrag „Read“ reagiert: 👍 1'];
        yield 'two, de' => [2, 'de', '2 Personen haben auf Ihren Beitrag „Read“ reagiert: 👍 2'];
    }

    /**
     * @param array<string, scalar|null> $parameters
     */
    private function render(array $parameters, string $locale): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans('content.reaction_received.message', $parameters, 'notification', $locale);
    }
}
