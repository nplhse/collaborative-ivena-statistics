<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Display;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Application\Display\EncounterRecordCount;
use App\Encounter\Application\Display\EncounterRecordCountRegistry;
use App\Encounter\Contract\Display\EncounterRecordCountProviderInterface;
use App\Encounter\Contract\Schema\EncounterDimensionInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EncounterRecordCountRegistryTest extends TestCase
{
    public function testWithoutEncountersNoProviderIsAsked(): void
    {
        /** @var \ArrayObject<int, list<int>> $asked */
        $asked = new \ArrayObject();
        $registry = new EncounterRecordCountRegistry([$this->provider('b_schema', [1 => 2], $asked)], new EncounterDimensionRegistry([]));

        self::assertSame([], $registry->forEncounters([]));
        self::assertCount(0, $asked);
    }

    public function testCountsAreGroupedByEncounterInSchemaOrderAndZeroCountsAreLeftOut(): void
    {
        $registry = new EncounterRecordCountRegistry(
            [$this->provider('b_schema', [1 => 2, 2 => 0]), $this->provider('a_schema', [1 => 1, 3 => 4])],
            new EncounterDimensionRegistry([]),
        );

        $counts = $registry->forEncounters([1, 2, 3]);

        self::assertSame([1, 3], array_keys($counts), 'Encounter 2 has no record: a count of 0 is no badge.');
        self::assertSame([['a_schema', 1], ['b_schema', 2]], $this->summary($counts[1]));
        self::assertSame([['a_schema', 4]], $this->summary($counts[3]));
    }

    public function testTheLabelComesFromTheDimensionOrIsTheSchemaName(): void
    {
        $dimension = $this->createStub(EncounterDimensionInterface::class);
        $dimension->method('schema')->willReturn('a_schema');
        $dimension->method('label')->willReturn(new TranslatableMessage('a.label'));
        $registry = new EncounterRecordCountRegistry(
            [$this->provider('a_schema', [1 => 1]), $this->provider('unknown', [1 => 1])],
            new EncounterDimensionRegistry([$dimension]),
        );

        $counts = $registry->forEncounters([1])[1];

        self::assertSame('a.label', $this->label($counts[0]->label));
        self::assertSame('unknown', $this->label($counts[1]->label));
    }

    /**
     * @param list<EncounterRecordCount> $counts
     *
     * @return list<array{string, int}>
     */
    private function summary(array $counts): array
    {
        return array_map(static fn (EncounterRecordCount $count): array => [$count->schema, $count->count], $counts);
    }

    private function label(TranslatableInterface $label): string
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return $label->trans($translator);
    }

    /**
     * @param array<int, int>                   $counts
     * @param \ArrayObject<int, list<int>>|null $asked  the ids of each call
     */
    private function provider(string $schema, array $counts, ?\ArrayObject $asked = null): EncounterRecordCountProviderInterface
    {
        return new readonly class($schema, $counts, $asked ?? new \ArrayObject()) implements EncounterRecordCountProviderInterface {
            /**
             * @param array<int, int>              $counts
             * @param \ArrayObject<int, list<int>> $asked
             */
            public function __construct(
                private string $schema,
                private array $counts,
                private \ArrayObject $asked,
            ) {
            }

            #[\Override]
            public function schema(): string
            {
                return $this->schema;
            }

            #[\Override]
            public function recordCounts(array $encounterIds): array
            {
                $this->asked->append($encounterIds);

                return array_intersect_key($this->counts, array_flip($encounterIds));
            }
        };
    }
}
