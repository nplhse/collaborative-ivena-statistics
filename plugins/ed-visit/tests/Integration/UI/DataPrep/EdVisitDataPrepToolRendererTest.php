<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\UI\DataPrep;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\UI\DataPrep\DataPrepToolRenderer;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The ed_visit contribution in the offline data preparation tool as the download serves it (ADR 026, #1301): the
 * schema module, the key rules of the dimension, the ORBIS-MTS profile, the MTS catalog and the department names.
 */
#[ResetDatabase]
final class EdVisitDataPrepToolRendererTest extends KernelTestCase
{
    use Factories;

    private string $html;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $createdBy = UserFactory::createOne();
        DepartmentFactory::createOne(['name' => 'Unfallchirurgie', 'createdBy' => $createdBy]);
        DepartmentFactory::createOne(['name' => 'Allgemeine Innere Medizin', 'createdBy' => $createdBy]);
        $renderer = self::getContainer()->get(DataPrepToolRenderer::class);
        self::assertInstanceOf(DataPrepToolRenderer::class, $renderer);

        $this->html = $renderer->render();
    }

    public function testTheSchemaModuleIsInlined(): void
    {
        self::assertStringContainsString("prep.registerSchema('ed_visit'", $this->html, 'the ed_visit schema module is inlined (#1301)');
    }

    public function testTheKeyRulesComeFromTheDimension(): void
    {
        self::assertSame(new EdVisitDimension()->keyRules(1)->toArray(), $this->config()['schemas']['ed_visit']['keys'], 'the key rules come from the dimension (#1301)');
    }

    public function testTheDepartmentNamesTheImportResolvesAreBundled(): void
    {
        self::assertSame(
            ['format' => 'encounter-name-list', 'version' => 1, 'id' => 'department-names', 'names' => ['Allgemeine Innere Medizin', 'Unfallchirurgie']],
            $this->config()['catalogs']['department-names'],
            'bundled at download, without a public URL (#1638)',
        );
    }

    public function testProfileFieldContractAndTheOfflineMtsCatalogAreBundled(): void
    {
        self::assertStringContainsString('"id":"orbis-mts"', $this->html, 'public profile is bundled');
        self::assertStringContainsString('"name":"visit_fingerprint"', $this->html, 'field contract is bundled');
        self::assertStringContainsString('"mts-de":{"format":"encounter-mts-catalog","version":1,"id":"mts-de"', $this->html, 'the bundled MTS catalog is the offline fallback (#1157)');
        self::assertStringContainsString('"catalogUrls":{"mts-de":"http://localhost/data-prep/mts-catalog.json"}', $this->html);
    }

    public function testTheContentSecurityPolicyAllowsTheMtsCatalog(): void
    {
        self::assertStringContainsString('connect-src http://localhost/data-prep/latest.json http://localhost/data-prep/mts-catalog.json;', $this->html, 'the tool refreshes the MTS catalog at start (#1157)');
    }

    public function testTheContributionLabelsTheLocalMapSectionsAndValues(): void
    {
        $messages = $this->config()['schemaMessages']['ed_visit'];
        self::assertSame('stations', $messages['mapSection_stations']);
        self::assertSame('Intensive care', $messages['mapValue_stations_icu']);
        self::assertSame('Admitted to this hospital', $messages['mapValue_dispositions_admitted']);
        self::assertArrayHasKey('mapWhy', $messages, 'step 2 explains the ED codes (#2743)');
    }

    /**
     * @return array{schemas: array<string, array{keys: mixed}>, catalogs: array<string, mixed>, schemaMessages: array<string, array<string, string>>}
     */
    private function config(): array
    {
        self::assertSame(1, preg_match('/<script type="application\/json" id="data-prep-config">(.*?)<\/script>/s', $this->html, $match));
        /** @var array{schemas: array<string, array{keys: mixed}>, catalogs: array<string, mixed>, schemaMessages: array<string, array<string, string>>} $config */
        $config = json_decode($match[1], true, 512, \JSON_THROW_ON_ERROR);

        return $config;
    }
}
