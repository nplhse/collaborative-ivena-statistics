<?php

declare(strict_types=1);

namespace App\Tests\Support\Plugin\Fixture;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** A hook-like class for the test of PluginApiSignatures. */
#[AutoconfigureTag('app.sample')]
abstract class SignatureSample implements \Countable
{
    public const string NAME = 'sample';

    private const string HIDDEN = 'hidden';

    public ?string $label = null;

    public function __construct(
        public readonly int $limit,
        private readonly string $secret = self::HIDDEN,
    ) {
    }

    /**
     * @param list<string> $tags
     */
    public function describe(string $title, array $tags = [], SignatureSampleCase $case = SignatureSampleCase::First): string
    {
        return $title.implode('', $tags).$case->value.$this->secret;
    }

    abstract protected function prefix(): string;
}
