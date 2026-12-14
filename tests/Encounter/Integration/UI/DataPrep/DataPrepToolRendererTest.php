<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\UI\DataPrep;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\UI\DataPrep\DataPrepToolRenderer;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The offline data preparation tool as the download serves it (ADR 026, #1051): one self-contained HTML page
 * with the core script, the schema modules and the configuration of the registered contributions inlined. The
 * download response itself is covered by DataPrepToolControllerTest::testBetaUserDownloadsTheSelfContainedTool.
 */
#[ResetDatabase]
final class DataPrepToolRendererTest extends KernelTestCase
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

    public function testTheContentSecurityPolicyAllowsOnlyTheUpdateCheckAndTheCatalog(): void
    {
        self::assertStringContainsString(
            "content=\"default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; connect-src http://localhost/data-prep/latest.json http://localhost/data-prep/mts-catalog.json; base-uri 'none'; form-action 'none'\"",
            str_replace('&#039;', "'", $this->html),
        );
    }

    public function testThePageLoadsNoExternalResources(): void
    {
        self::assertDoesNotMatchRegularExpression('/<(script|link|img|iframe)[^>]+(src|href)=/i', $this->html, 'no external resources');
        self::assertSame(3, preg_match_all('/https?:\/\//', strip_tags($this->html)), 'the update check, the MTS catalog and the shown upload address are the only URLs');
    }

    public function testTheUploadStepLinksTheUploadPageWithoutAllowingARequestToIt(): void
    {
        self::assertStringContainsString('<a id="upload-link" class="button" href="http://localhost/import/new" target="_blank" rel="noopener noreferrer">', $this->html, 'the upload step links the upload page of the application (#2467)');
        self::assertStringNotContainsString('connect-src http://localhost/import/new', $this->html, 'the tool sends nothing to the upload page');
    }

    public function testTheCoreScriptAndTheSchemaModuleAreInlined(): void
    {
        self::assertStringContainsString('globalThis.EncounterDataPrep', $this->html, 'core script is inlined');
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

    public function testTheMessagesOfTheToolAreBundled(): void
    {
        self::assertStringContainsString('"catalogCounts":"diagrams: {diagrams}, indicators: {indicators}, aliases: {aliases}."', $this->html, 'placeholders are filled in by the tool');
        self::assertStringContainsString('id="map-save"', $this->html, 'the local map editor can save the map (#1130)');
        self::assertStringContainsString('"careLevel_icu":', $this->html, 'the editor labels care levels');
    }

    /**
     * @return array{schemas: array<string, array{keys: mixed}>, catalogs: array<string, mixed>}
     */
    private function config(): array
    {
        self::assertSame(1, preg_match('/<script type="application\/json" id="data-prep-config">(.*?)<\/script>/s', $this->html, $match));
        /** @var array{schemas: array<string, array{keys: mixed}>, catalogs: array<string, mixed>} $config */
        $config = json_decode($match[1], true, 512, \JSON_THROW_ON_ERROR);

        return $config;
    }
}
