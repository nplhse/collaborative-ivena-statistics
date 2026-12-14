<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\UI\DataPrep;

use App\Encounter\UI\DataPrep\DataPrepContributions;
use App\Tests\Support\Kernel\KernelWithoutEncounterSchemas;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The application without any encounter schema (#1300 step 5) registers no contribution to the data preparation
 * tool (#1301). Without one, HideDataPrepWithoutContributionsListener hides the tool's pages and DataPrepToolProvider
 * its entry on the Tools page (both unit tested); NoEncounterSchemaTest checks the pages over HTTP.
 */
final class DataPrepContributionsWithoutSchemasTest extends KernelTestCase
{
    #[\Override]
    protected static function getKernelClass(): string
    {
        return KernelWithoutEncounterSchemas::class;
    }

    public function testWithoutAnySchemaTheToolHasNoContribution(): void
    {
        self::bootKernel();

        $contributions = self::getContainer()->get(DataPrepContributions::class);

        self::assertInstanceOf(DataPrepContributions::class, $contributions);
        self::assertTrue($contributions->isEmpty());
    }
}
