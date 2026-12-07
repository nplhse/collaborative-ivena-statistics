<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Pattern\Infrastructure\Sampling;

use App\DataFixtures\Pattern\Infrastructure\Sampling\WeightedCategoricalSampler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class WeightedCategoricalSamplerTest extends TestCase
{
    #[Test]
    public function normalizeScalesWeightsToOne(): void
    {
        $sampler = new WeightedCategoricalSampler();

        $normalized = $sampler->normalize(['a' => 2, 'b' => 2]);

        self::assertEqualsWithDelta(0.5, $normalized['a'], 0.0001);
        self::assertEqualsWithDelta(0.5, $normalized['b'], 0.0001);
    }

    #[Test]
    public function sampleReturnsOnlyKnownLabels(): void
    {
        $sampler = new WeightedCategoricalSampler();

        $label = $sampler->sample(['red' => 1, 'blue' => 3], new Randomizer(new Mt19937(1)));

        self::assertContains($label, ['red', 'blue']);
    }

    #[Test]
    public function sampleCoercesNumericYamlKeysToString(): void
    {
        $sampler = new WeightedCategoricalSampler();

        $label = $sampler->sample([1 => 1, 2 => 1, 3 => 1], new Randomizer(new Mt19937(1)));

        self::assertIsString($label);
        self::assertContains($label, ['1', '2', '3']);
    }

    #[Test]
    public function theSameStreamGivesTheSameSequence(): void
    {
        self::assertSame($this->draw(7), $this->draw(7));
    }

    #[Test]
    public function anotherStreamGivesAnotherSequence(): void
    {
        self::assertNotSame($this->draw(7), $this->draw(8));
    }

    /**
     * Probability 0 never and 1 always comes true, whatever the stream draws.
     */
    #[Test]
    #[DataProvider('bounds')]
    public function bernoulliHonoursTheBounds(float $probability, bool $expected): void
    {
        $sampler = new WeightedCategoricalSampler();
        $random = new Randomizer(new Mt19937(3));

        $draws = array_map(static fn (): bool => $sampler->sampleBernoulli($probability, $random), range(1, 20));

        self::assertSame(array_fill(0, 20, $expected), $draws);
    }

    /**
     * @return iterable<string, array{float, bool}>
     */
    public static function bounds(): iterable
    {
        yield 'never' => [0.0, false];
        yield 'always' => [1.0, true];
    }

    /**
     * 30 categories and 30 coin flips of one stream, alternately.
     *
     * @return list<string>
     */
    private function draw(int $seed): array
    {
        $sampler = new WeightedCategoricalSampler();
        $random = new Randomizer(new Mt19937($seed));
        $labels = [];
        for ($i = 0; $i < 30; ++$i) {
            $labels[] = $sampler->sample(['a' => 1, 'b' => 1, 'c' => 1], $random);
            $labels[] = $sampler->sampleBernoulli(0.5, $random) ? 'yes' : 'no';
        }

        return $labels;
    }
}
