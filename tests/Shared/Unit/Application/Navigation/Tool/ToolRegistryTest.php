<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Navigation\Tool;

use App\Shared\Application\Navigation\Tool\Tool;
use App\Shared\Application\Navigation\Tool\ToolCategory;
use App\Shared\Application\Navigation\Tool\ToolProviderInterface;
use App\Shared\Application\Navigation\Tool\ToolRegistry;
use App\Shared\Application\Navigation\Tool\ToolTopic;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ToolRegistryTest extends TestCase
{
    public function testWithoutToolsNoToolIsAvailable(): void
    {
        $registry = new ToolRegistry([$this->provider()], $this->translator());

        $tools = $registry->availableTools();

        self::assertSame([], $tools);
    }

    public function testWithoutToolsThereAreNoGroups(): void
    {
        $registry = new ToolRegistry([$this->provider()], $this->translator());

        $groups = $registry->groupedByCategory();

        self::assertSame([], $groups);
    }

    public function testWithoutToolsTheRegistryHasNoTools(): void
    {
        $registry = new ToolRegistry([$this->provider()], $this->translator());

        $hasTools = $registry->hasTools();

        self::assertFalse($hasTools);
    }

    public function testWithAToolTheRegistryHasTools(): void
    {
        $registry = new ToolRegistry([$this->provider($this->tool('prep', ToolCategory::DataPreparation))], $this->translator());

        $hasTools = $registry->hasTools();

        self::assertTrue($hasTools);
    }

    public function testToolsAreOrderedByCategoryThenByTranslatedTitleInTheLocale(): void
    {
        $registry = new ToolRegistry([
            $this->provider($this->tool('prep', ToolCategory::DataPreparation)),
            $this->provider($this->tool('zuordnung', ToolCategory::Matching), $this->tool('aerzte', ToolCategory::Matching)),
            $this->provider($this->tool('abgleich', ToolCategory::Matching)),
        ], $this->translator('de', ['zuordnung' => 'Zuordnung', 'aerzte' => 'Ärzte-Review', 'abgleich' => 'Abgleich', 'prep' => 'Aufbereitung']));

        $tools = $registry->availableTools();

        self::assertSame(
            ['abgleich', 'aerzte', 'zuordnung', 'prep'],
            array_map(static fn (Tool $tool): string => $tool->key, $tools),
            'German collation puts "Ärzte" after "Abgleich", not after "Zuordnung" as a byte sort would.',
        );
    }

    public function testEqualTitlesFallBackToTheKey(): void
    {
        $registry = new ToolRegistry([
            $this->provider($this->tool('b', ToolCategory::Matching), $this->tool('a', ToolCategory::Matching)),
        ], $this->translator('en', ['a' => 'Review', 'b' => 'Review']));

        $tools = $registry->availableTools();

        self::assertSame(['a', 'b'], array_map(static fn (Tool $tool): string => $tool->key, $tools));
    }

    public function testGroupsFollowTheCategoryOrderAndSkipEmptyCategories(): void
    {
        $registry = new ToolRegistry([
            $this->provider($this->tool('prep', ToolCategory::DataPreparation)),
        ], $this->translator());

        $groups = $registry->groupedByCategory();

        self::assertCount(1, $groups);
        self::assertSame(ToolCategory::DataPreparation, $groups[0]->category);
        self::assertSame(['prep'], array_map(static fn (Tool $tool): string => $tool->key, $groups[0]->tools));
    }

    public function testAvailableTopicsAreUniqueAndFollowTheTopicOrder(): void
    {
        $registry = new ToolRegistry([
            $this->provider($this->tool('prep', ToolCategory::DataPreparation, ToolTopic::Imports, ToolTopic::Encounters)),
            $this->provider($this->tool('review', ToolCategory::Matching, ToolTopic::Encounters, ToolTopic::Allocations)),
            $this->provider($this->tool('plain', ToolCategory::Matching)),
        ], $this->translator());

        $topics = $registry->availableTopics();

        self::assertSame(
            [ToolTopic::Allocations, ToolTopic::Encounters, ToolTopic::Imports],
            $topics,
            'Indications is no topic of any tool and stays out; the others follow the order of ToolTopic.',
        );
    }

    public function testATopicKeepsOnlyItsToolsAndDropsCategoriesLeftEmpty(): void
    {
        $registry = $this->registryWithTopics();

        $groups = $registry->groupedByCategory(ToolTopic::Allocations);

        self::assertCount(1, $groups);
        self::assertSame(ToolCategory::Matching, $groups[0]->category);
        self::assertSame(['review'], array_map(static fn (Tool $tool): string => $tool->key, $groups[0]->tools));
    }

    public function testWithoutATopicEveryCategoryIsListed(): void
    {
        $registry = $this->registryWithTopics();

        $groups = $registry->groupedByCategory();

        self::assertCount(2, $groups, 'Without a topic every tool is listed.');
    }

    public function testDuplicateKeysAreRejected(): void
    {
        $registry = new ToolRegistry([
            $this->provider($this->tool('review', ToolCategory::Matching)),
            $this->provider($this->tool('review', ToolCategory::DataPreparation)),
        ], $this->translator());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Tool key "review" is registered more than once.');

        $registry->availableTools();
    }

    private function registryWithTopics(): ToolRegistry
    {
        return new ToolRegistry([
            $this->provider($this->tool('prep', ToolCategory::DataPreparation, ToolTopic::Imports)),
            $this->provider($this->tool('review', ToolCategory::Matching, ToolTopic::Allocations), $this->tool('conflicts', ToolCategory::Matching)),
        ], $this->translator());
    }

    public function testRelatedToolsAreTheOtherToolsOfTheTopicInTheUsualOrder(): void
    {
        $registry = new ToolRegistry([
            $this->provider(
                $this->tool('review', ToolCategory::Matching, ToolTopic::Encounters),
                $this->tool('validation', ToolCategory::Matching, ToolTopic::Encounters),
                $this->tool('export', ToolCategory::DataExport, ToolTopic::Allocations),
            ),
            $this->provider($this->tool('prep', ToolCategory::DataPreparation, ToolTopic::Encounters, ToolTopic::Imports)),
        ], $this->translator());

        $related = $registry->relatedTools('review', ToolTopic::Encounters);

        self::assertSame(['validation', 'prep'], array_map(static fn (Tool $tool): string => $tool->key, $related));
    }

    public function testATopicWithoutOtherToolsHasNoRelatedTools(): void
    {
        $registry = new ToolRegistry([$this->provider($this->tool('review', ToolCategory::Matching, ToolTopic::Encounters))], $this->translator());

        self::assertSame([], $registry->relatedTools('review', ToolTopic::Encounters));
    }

    private function tool(string $key, ToolCategory $category, ToolTopic ...$topics): Tool
    {
        return new Tool($key, $key, 'description', 'shared', 'app_tools_index', 'tabler:tool', $category, topics: array_values($topics));
    }

    /**
     * @param array<string, string> $titles translation by key; unknown keys translate to themselves
     */
    private function translator(string $locale = 'en', array $titles = []): TranslatorInterface
    {
        return new readonly class($locale, $titles) implements TranslatorInterface {
            /**
             * @param array<string, string> $titles
             */
            public function __construct(private string $locale, private array $titles)
            {
            }

            /**
             * @param array<string, mixed> $parameters
             */
            #[\Override]
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $this->titles[$id] ?? $id;
            }

            #[\Override]
            public function getLocale(): string
            {
                return $this->locale;
            }
        };
    }

    private function provider(Tool ...$tools): ToolProviderInterface
    {
        return new readonly class(array_values($tools)) implements ToolProviderInterface {
            /**
             * @param list<Tool> $tools
             */
            public function __construct(private array $tools)
            {
            }

            #[\Override]
            public function tools(): array
            {
                return $this->tools;
            }
        };
    }
}
