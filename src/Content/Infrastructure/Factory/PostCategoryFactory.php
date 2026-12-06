<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Factory;

use App\Content\Domain\Entity\PostCategory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Clock;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<PostCategory>
 */
final class PostCategoryFactory extends PersistentObjectFactory
{
    /** Spread of the default creation time: one year, as Faker's former `dateTimeThisYear()`. */
    private const int DATE_SPREAD_SECONDS = 365 * 24 * 3600;

    #[\Override]
    public static function class(): string
    {
        return PostCategory::class;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    protected function defaults(): array
    {
        $name = self::faker()->unique()->words(2, true);
        $name = \is_array($name) ? implode(' ', $name) : $name;

        return [
            'createdAt' => self::createdBefore(Clock::get()->now()),
            'createdBy' => UserFactory::new()->withoutAutorefresh(),
            'name' => $name,
            'slug' => strtolower(new AsciiSlugger()->slug($name)->toString()),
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
