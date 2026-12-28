<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Architecture;

use App\Tests\Support\Plugin\Fixture\SignatureSample;
use App\Tests\Support\Plugin\Fixture\SignatureSampleCase;
use App\Tests\Support\Plugin\PluginApiSignatures;
use PHPUnit\Framework\TestCase;

final class PluginApiSignaturesTest extends TestCase
{
    public function testAClassShowsWhatAPluginMayRelyOn(): void
    {
        $class = SignatureSample::class;
        $case = SignatureSampleCase::class;

        self::assertSame([
            $class.': abstract class',
            $class.': implements Countable',
            $class.': #[Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag(\'app.sample\')]',
            $class.'::const NAME = \'sample\'',
            $class.'::$label: public ?string = NULL',
            $class.'::$limit: public readonly int',
            $class.'::__construct(int $limit, string $secret = self::HIDDEN)',
            $class.'::describe(string $title, array $tags = [], '.$case.' $case = '.$case.'::First): string',
            $class.'::protected abstract prefix(): string',
            $class.'::count()',
        ], PluginApiSignatures::ofClass($class));
    }

    public function testAnEnumShowsItsCasesWithoutThePhpMembersOfEveryEnum(): void
    {
        $case = SignatureSampleCase::class;

        self::assertSame([
            $case.': enum: string',
            $case.'::case First = \'first\'',
            $case.'::case Second = \'second\'',
        ], PluginApiSignatures::ofClass($case));
    }
}
