<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\UI\DataPrep;

use App\Encounter\UI\DataPrep\DataPrepToolRenderer;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The offline data preparation tool as the download serves it (ADR 026, #1051): one self-contained HTML page
 * with the core script, the schema modules and the configuration of the registered contributions inlined, here with
 * the `test_visit` contribution of the test bundle (#2731). The download response itself is covered by
 * DataPrepToolControllerTest::testBetaUserDownloadsTheSelfContainedTool; the ed_visit contribution by
 * EdVisitDataPrepToolRendererTest in the ED visit plugin.
 */
#[ResetDatabase]
final class DataPrepToolRendererTest extends KernelTestCase
{
    private string $html;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $renderer = self::getContainer()->get(DataPrepToolRenderer::class);
        self::assertInstanceOf(DataPrepToolRenderer::class, $renderer);

        $this->html = $renderer->render();
    }

    public function testTheContentSecurityPolicyAllowsOnlyTheUpdateCheckAndTheCatalogUrls(): void
    {
        $connect = implode(' ', ['http://localhost/data-prep/latest.json', ...array_values($this->config()['catalogUrls'])]);

        self::assertStringContainsString(
            "content=\"default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; connect-src {$connect}; base-uri 'none'; form-action 'none'\"",
            str_replace('&#039;', "'", $this->html),
        );
    }

    public function testThePageLoadsNoExternalResources(): void
    {
        self::assertDoesNotMatchRegularExpression('/<(script|link|img|iframe)[^>]+(src|href)=/i', $this->html, 'no external resources');
        self::assertSame(2 + \count($this->config()['catalogUrls']), preg_match_all('/https?:\/\//', strip_tags($this->html)), 'the update check, the catalog URLs and the shown upload address are the only URLs');
    }

    public function testTheUploadStepLinksTheUploadPageWithoutAllowingARequestToIt(): void
    {
        self::assertStringContainsString('<a id="upload-link" class="button" href="http://localhost/import/new" target="_blank" rel="noopener noreferrer">', $this->html, 'the upload step links the upload page of the application (#2467)');
        self::assertStringNotContainsString('connect-src http://localhost/import/new', $this->html, 'the tool sends nothing to the upload page');
    }

    public function testTheCoreScriptAndTheSchemaModuleAreInlined(): void
    {
        self::assertStringContainsString('globalThis.EncounterDataPrep', $this->html, 'core script is inlined');
        self::assertStringContainsString("prep.registerSchema('test_visit'", $this->html, 'the schema module of the contribution is inlined (#1301)');
    }

    public function testTheKeyRulesComeFromTheDimension(): void
    {
        self::assertSame(new TestVisitDimension()->keyRules(1)->toArray(), $this->config()['schemas']['test_visit']['keys'], 'the key rules come from the dimension (#1301)');
    }

    public function testProfileFieldContractAndCatalogsWithoutRouteAreBundled(): void
    {
        self::assertStringContainsString('"id":"test-visit-poc"', $this->html, 'public profile is bundled');
        self::assertSame(['visit_fingerprint', 'case_key', 'arrived_at', 'age', 'gender'], array_column($this->config()['schemas']['test_visit']['fields'], 'name'), 'field contract is bundled');
        self::assertSame(['F', 'M'], $this->config()['catalogs']['test-visit-gender-names']['names'], 'a catalog without route is bundled (#1638)');
        self::assertSame('test-visit-codes', $this->config()['catalogs']['test-visit-codes']['format']);
        self::assertArrayNotHasKey('test-visit-codes', $this->config()['catalogUrls'], 'a catalog without route gets no URL');
    }

    public function testTheMessagesOfTheToolAreBundled(): void
    {
        self::assertSame('Skipped: no time in {columns}', $this->config()['messages']['skipped_noAnchor'], 'placeholders are filled in by the tool');
        self::assertSame([
            'skipped_noAge' => 'Skipped: no age',
            'skipped_noGender' => 'Skipped: no gender',
            'reportGenderFromLocalMap' => 'Gender from the local map',
            'catalogCodes' => 'test codes: {complaints} complaints',
            'mapSection_genderCodes' => 'gender codes',
        ], $this->config()['schemaMessages']['test_visit'], 'the texts of a schema module come from its contribution, translated in its domain (#2743)');
        self::assertSame([], $this->config()['schemaMessages']['inpatient_stay']);
        self::assertStringContainsString('id="map-save"', $this->html, 'the local map editor can save the map (#1130)');
        self::assertArrayNotHasKey('careLevel_icu', $this->config()['messages'], 'the values of a map section are labelled by its contribution (#2743)');
        self::assertSame('not needed', $this->config()['messages']['stepState_notNeeded']);
    }

    /**
     * @return array{schemas: array<string, array{keys: mixed, fields: list<array<string, mixed>>}>, catalogs: array<string, array<string, mixed>>, catalogUrls: array<string, string>, messages: array<string, string>, schemaMessages: array<string, array<string, string>>}
     */
    private function config(): array
    {
        self::assertSame(1, preg_match('/<script type="application\/json" id="data-prep-config">(.*?)<\/script>/s', $this->html, $match));
        /** @var array{schemas: array<string, array{keys: mixed, fields: list<array<string, mixed>>}>, catalogs: array<string, array<string, mixed>>, catalogUrls: array<string, string>, messages: array<string, string>, schemaMessages: array<string, array<string, string>>} $config */
        $config = json_decode($match[1], true, 512, \JSON_THROW_ON_ERROR);

        return $config;
    }
}
