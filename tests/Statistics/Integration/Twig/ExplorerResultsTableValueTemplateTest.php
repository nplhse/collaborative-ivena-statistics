<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerValueState;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

final class ExplorerResultsTableValueTemplateTest extends KernelTestCase
{
    #[DataProvider('provideValues')]
    public function testAStateHasASignAndAnAccessibleText(string|ExplorerValueState $value, string $expected): void
    {
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/analysis_explorer/_results_table_value.html.twig', ['value' => $value]);

        self::assertSame($expected, strip_tags($html));
    }

    /**
     * @return iterable<string, array{string|ExplorerValueState, string}>
     */
    public static function provideValues(): iterable
    {
        yield 'number' => ['0 %', '0 %'];
        yield 'hidden' => ['hidden', 'hidden'];
        yield 'missing' => [ExplorerValueState::Missing, '–not available'];
        yield 'not applicable' => [ExplorerValueState::NotApplicable, 'n/anot applicable'];
    }
}
