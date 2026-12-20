<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Display;

use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Application\Display\RecordSectionRegistry;
use App\Encounter\Application\Plugin\EncounterPluginResolver;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Encounter\Contract\Display\RecordSection;
use App\Encounter\Contract\Display\RecordSectionProviderInterface;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Record sections of one encounter per plugin (ADR 059, #2900): the sections of a plugin only with VIEW_CASES for it,
 * and whether the viewer may review the encounter's assignment. The providers of this test belong to the plugin
 * `inpatient_stay` when its bundle is registered with this folder, and to no plugin otherwise.
 */
final class RecordSectionRegistryTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{string, string|null}>, list<string>}>
     */
    public static function sectionGrants(): iterable
    {
        yield 'view cases for the plugin' => [[[EncounterAttribute::VIEW_CASES, 'inpatient_stay']], ['stay']];
        yield 'view cases for another plugin' => [[[EncounterAttribute::VIEW_CASES, 'ed_visit']], []];
        yield 'review for the plugin only' => [[[EncounterAttribute::REVIEW, 'inpatient_stay']], []];
    }

    /**
     * @param list<array{string, string|null}> $grants
     * @param list<string>                     $expected section keys
     */
    #[DataProvider('sectionGrants')]
    public function testTheSectionsOfAPluginNeedViewCasesForIt(array $grants, array $expected): void
    {
        $registry = $this->registry([$this->provider(['stay'])], $grants, pluginBundle: true);

        $sections = $registry->forEncounter(1, new Hospital());

        self::assertSame($expected, array_map(static fn (RecordSection $section): string => $section->key, $sections));
    }

    public function testTheSectionsOfAProviderWithoutPluginNeedViewCasesForAllPlugins(): void
    {
        $provider = $this->provider(['probe']);

        self::assertCount(1, $this->registry([$provider], [[EncounterAttribute::VIEW_CASES, null]], pluginBundle: false)->forEncounter(1, new Hospital()));
        self::assertSame([], $this->registry([$provider], [[EncounterAttribute::VIEW_CASES, 'inpatient_stay']], pluginBundle: false)->forEncounter(1, new Hospital()));
    }

    public function testAnUnknownHospitalHasNoVisibleSections(): void
    {
        $registry = $this->registry([$this->provider(['stay'])], [[EncounterAttribute::VIEW_CASES, 'inpatient_stay']], pluginBundle: true);

        self::assertSame([], $registry->visibleSections(1, 404));
    }

    /**
     * @return iterable<string, array{list<string>, list<array{string, string|null}>, bool}>
     */
    public static function reviewGrants(): iterable
    {
        yield 'records of the plugin, review for it' => [['stay'], [[EncounterAttribute::REVIEW, 'inpatient_stay']], true];
        yield 'records of the plugin, review for another plugin' => [['stay'], [[EncounterAttribute::REVIEW, 'ed_visit']], false];
        yield 'no records, review for all plugins' => [[], [[EncounterAttribute::REVIEW, null]], true];
        yield 'no records, review for a plugin' => [[], [[EncounterAttribute::REVIEW, 'inpatient_stay']], false];
    }

    /**
     * @param list<string>                     $records section keys of the plugin's provider
     * @param list<array{string, string|null}> $grants
     */
    #[DataProvider('reviewGrants')]
    public function testTheAssignmentNeedsReviewForAPluginWithRecordsAtTheEncounter(array $records, array $grants, bool $expected): void
    {
        $registry = $this->registry([$this->provider($records)], $grants, pluginBundle: true);

        self::assertSame($expected, $registry->mayReviewAssignment(1, new Hospital()));
    }

    /**
     * @param list<RecordSectionProviderInterface> $providers
     * @param list<array{string, string|null}>     $grants
     */
    private function registry(array $providers, array $grants, bool $pluginBundle): RecordSectionRegistry
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute, mixed $subject = null): bool => $subject instanceof EncounterGrantSubject
                && \in_array([$attribute, $subject->pluginKey], $grants, true),
        );

        $plugins = new EncounterPluginResolver(
            new EncounterDimensionRegistry([]),
            $pluginBundle ? ['InpatientStayTestBundle' => InpatientStayTestBundle::class] : [],
            $pluginBundle ? ['InpatientStayTestBundle' => ['path' => __DIR__, 'namespace' => __NAMESPACE__]] : [],
        );

        $hospitals = $this->createStub(HospitalLookupInterface::class);
        $hospitals->method('findById')->willReturn(null);

        return new RecordSectionRegistry($checker, $plugins, $hospitals, $providers);
    }

    /**
     * @param list<string> $keys
     */
    private function provider(array $keys): RecordSectionProviderInterface
    {
        return new readonly class($keys) implements RecordSectionProviderInterface {
            /**
             * @param list<string> $keys
             */
            public function __construct(private array $keys)
            {
            }

            #[\Override]
            public function sectionsForEncounter(int $encounterId): array
            {
                return array_map(static fn (string $key): RecordSection => new RecordSection($key, 'section.html.twig'), $this->keys);
            }
        };
    }
}
