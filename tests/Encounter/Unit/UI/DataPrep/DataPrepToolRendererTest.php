<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\DataPrep;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\UI\DataPrep\DataPrepContributions;
use App\Encounter\UI\DataPrep\DataPrepRelease;
use App\Encounter\UI\DataPrep\DataPrepToolRenderer;
use App\Tests\Encounter\Doubles\StubDataPrepContribution;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\Probe\ProbeDimension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * The renderer inlines the script modules of the contributions into the tool page (#1301).
 */
final class DataPrepToolRendererTest extends TestCase
{
    private const string DIRECTORY = '/encounter-data-prep-renderer-test';

    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().self::DIRECTORY;
        $this->removeDirectory();
        mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeDirectory();
    }

    public function testTheRendererRefusesAScriptWithAClosingScriptTag(): void
    {
        $script = $this->directory.'/module.js';
        file_put_contents($script, "console.log('</script>');");
        $renderer = new DataPrepToolRenderer(
            $this->createStub(Environment::class),
            $this->createStub(UrlGeneratorInterface::class),
            new DataPrepRelease('1.3.0', '1.0.0', '2026-11-17'),
            new DataPrepContributions(
                [StubDataPrepContribution::inDirectory($this->directory, 'probe', script: $script)],
                new EncounterDimensionRegistry([new InpatientStayDimension(), new ProbeDimension()]),
            ),
            \dirname(__DIR__, 5).'/src/Encounter/UI/DataPrep',
        );

        $this->expectExceptionMessageIsOrContains('must not contain a closing script tag');

        $renderer->render();
    }

    private function removeDirectory(): void
    {
        array_map(unlink(...), glob($this->directory.'/*') ?: []);
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }
}
