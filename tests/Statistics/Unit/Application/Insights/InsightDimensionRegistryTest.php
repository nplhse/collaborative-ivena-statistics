<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Insights;

use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Application\Insights\InsightDimensionProviderInterface;
use App\Statistics\Application\Insights\InsightDimensionRegistry;
use App\Statistics\Application\Insights\InsightNavPlacement;
use PHPUnit\Framework\TestCase;

final class InsightDimensionRegistryTest extends TestCase
{
    public function testTheFeaturedProviderIsTheOneMarkedFeatured(): void
    {
        $registry = $this->registry();

        $featured = $registry->featured();

        self::assertSame(InsightDimensionKey::Indications, $featured->key());
    }

    public function testPrimaryNavHoldsThePrimaryProvidersInTheirOrder(): void
    {
        $registry = $this->registry();

        $primaryNav = $registry->primaryNav();

        self::assertSame(
            [InsightDimensionKey::Indications, InsightDimensionKey::Assignments, InsightDimensionKey::Infections],
            array_map(static fn (InsightDimensionProviderInterface $provider): InsightDimensionKey => $provider->key(), $primaryNav),
        );
    }

    public function testOverviewTeasersLeaveOutTheFeaturedAndNestedProviders(): void
    {
        $registry = $this->registry();

        $teasers = $registry->overviewTeasers();

        self::assertSame(
            [InsightDimensionKey::Assignments, InsightDimensionKey::Infections],
            array_map(static fn (InsightDimensionProviderInterface $provider): InsightDimensionKey => $provider->key(), $teasers),
        );
    }

    public function testGetBySlugFindsTheProvider(): void
    {
        $registry = $this->registry();

        $provider = $registry->getBySlug('indications');

        self::assertSame(InsightDimensionKey::Indications, $provider?->key());
    }

    public function testGetBySlugReturnsNullForAnUnknownSlug(): void
    {
        $registry = $this->registry();

        $provider = $registry->getBySlug('unknown');

        self::assertNull($provider);
    }

    public function testUnknownDimensionThrows(): void
    {
        $registry = new InsightDimensionRegistry([]);

        $this->expectException(\InvalidArgumentException::class);
        $registry->get(InsightDimensionKey::Indications);
    }

    public function testFeaturedThrowsWhenMissing(): void
    {
        $registry = new InsightDimensionRegistry([
            $this->provider(InsightDimensionKey::Assignments, InsightNavPlacement::Primary, 30),
        ]);

        $this->expectException(\LogicException::class);
        $registry->featured();
    }

    /**
     * Providers in a shuffled order: indications (primary, featured, 10), groups (nested, 11), assignments (primary, 30),
     * infections (primary, 60).
     */
    private function registry(): InsightDimensionRegistry
    {
        return new InsightDimensionRegistry([
            $this->provider(InsightDimensionKey::Infections, InsightNavPlacement::Primary, 60),
            $this->provider(InsightDimensionKey::IndicationGroups, InsightNavPlacement::Nested, 11),
            $this->provider(InsightDimensionKey::Assignments, InsightNavPlacement::Primary, 30),
            $this->provider(InsightDimensionKey::Indications, InsightNavPlacement::Primary, 10, featured: true),
        ]);
    }

    private function provider(
        InsightDimensionKey $key,
        InsightNavPlacement $placement,
        int $order,
        bool $featured = false,
    ): InsightDimensionProviderInterface {
        $provider = $this->createStub(InsightDimensionProviderInterface::class);
        $provider->method('key')->willReturn($key);
        $provider->method('navPlacement')->willReturn($placement);
        $provider->method('navOrder')->willReturn($order);
        $provider->method('featuredOnOverview')->willReturn($featured);

        return $provider;
    }
}
