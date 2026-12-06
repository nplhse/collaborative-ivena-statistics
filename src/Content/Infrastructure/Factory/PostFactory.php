<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Factory;

use App\Content\Domain\Entity\Post;
use App\Content\Domain\Enum\PostStatus;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Zenstruck\Foundry\LazyValue;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Post>
 */
final class PostFactory extends PersistentObjectFactory
{
    /** Spread of the default creation time: one year, as Faker's former `dateTimeThisYear()`. */
    private const int DATE_SPREAD_SECONDS = 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return Post::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        $title = self::faker()->unique()->sentence(4);
        $publishedAt = Clock::get()->now()->modify('-1 day');

        return [
            'category' => LazyValue::new(static fn (): object => PostCategoryFactory::new()->withoutAutorefresh()->randomOrCreate()),
            'content' => '<p>'.self::faker()->realText().'</p>',
            'createdAt' => self::createdBefore($publishedAt),
            'createdBy' => LazyValue::new(static fn (): object => UserFactory::new()->withoutAutorefresh()->randomOrCreate()),
            'publishedAt' => $publishedAt,
            'slug' => strtolower(new AsciiSlugger()->slug($title)->toString()),
            'status' => PostStatus::PUBLISHED,
            'title' => $title,
            'tags' => PostTagFactory::new()->withoutAutorefresh()->range(1, 3),
        ];
    }

    /**
     * Up to a year before $before, in whole seconds: counted from the (mocked) clock, so the same seed and mocked time
     * give the same dates; Faker's own date methods count from the real time (#2217, ADR 021).
     */
    private static function createdBefore(\DateTimeImmutable $before): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.($before->getTimestamp() - self::faker()->numberBetween(0, self::DATE_SPREAD_SECONDS)))
            ->setTimezone($before->getTimezone());
    }
}
