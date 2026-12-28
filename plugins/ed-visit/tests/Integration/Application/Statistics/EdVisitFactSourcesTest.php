<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Application\Statistics;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\Encounter;
use App\Encounter\Domain\Enum\Gender;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Statistics\PluginAnalysisSupport;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Application\Statistics\EdVisitFactSources;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterDisposition;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Entity\Triage;
use Cois\Plugin\EdVisit\Domain\Enum\AnchorSource;
use Cois\Plugin\EdVisit\Domain\Enum\CareLevel;
use Cois\Plugin\EdVisit\Domain\Enum\CaseStatus;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCategory;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\EffectiveAssignments;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The view `ed_visit_facts` (ADR 059, #2845). Every visit is admitted and assessed at 10:00 unless a test says otherwise.
 */
#[ResetDatabase]
final class EdVisitFactSourcesTest extends KernelTestCase
{
    use EdVisitDataFixtures;
    use EncounterDataFixtures;
    use MatchingDataFixtures;
    use PluginAnalysisSupport;

    private Hospital $hospital;

    private Import $visits;

    private int $visit = 0;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $this->visits = $this->encounterImport($this->hospital, 'visits');
    }

    public function testAVisitWithoutValuesIsMissingInEveryDimension(): void
    {
        $id = $this->visit(null, null);

        self::assertSame([
            'encounter_id' => $id,
            'mts_category' => null,
            'mts_diagram' => null,
            'case_status' => null,
            'disposition' => null,
            'care_level' => null,
            'time_to_physician_class' => null,
            'physician_within_target' => null,
        ], $this->facts($id));
    }

    public function testCodesAreTakenOverAndAnAliasCountsForItsDiagram(): void
    {
        $this->connection()->executeStatement("INSERT INTO encounter_mts_alias (kind, code, label, target_code, created_at) VALUES ('diagram', 'brustschmerz', 'Brustschmerz', 'thoraxschmerz', LOCALTIMESTAMP), ('indicator', 'wunden', 'Wunden', 'schwellung', LOCALTIMESTAMP)");

        $alias = $this->facts($this->visit(MtsCategory::Red, '10:00', 'brustschmerz'));
        self::assertSame(['red', 'thoraxschmerz', 'inpatient', 'admitted', 'icu'], [$alias['mts_category'], $alias['mts_diagram'], $alias['case_status'], $alias['disposition'], $alias['care_level']]);
        self::assertSame('wunden', $this->facts($this->visit(MtsCategory::Red, '10:00', 'wunden'))['mts_diagram'], 'An alias of an indicator does not apply to a diagram.');
    }

    public function testTheTimeClassesIncludeTheirUpperBound(): void
    {
        $expected = [
            '09:59' => null,
            '10:00' => 'up_to_10',
            '10:10' => 'up_to_10',
            '10:11' => '11_to_30',
            '10:30' => '11_to_30',
            '10:31' => '31_to_60',
            '11:00' => '31_to_60',
            '11:01' => '61_to_120',
            '12:00' => '61_to_120',
            '12:01' => '121_to_240',
            '14:00' => '121_to_240',
            '14:01' => 'over_240',
            '2026-10-13 10:00' => 'over_240',
            '2026-10-13 10:01' => null,
        ];

        $actual = [];
        foreach (array_keys($expected) as $physician) {
            $actual[$physician] = $this->facts($this->visit(null, $physician))['time_to_physician_class'];
        }

        self::assertSame($expected, $actual);
    }

    /**
     * The view repeats the target minutes of the enum in SQL. For each category the last minute of the target is "yes"
     * and the next one "no".
     */
    public function testTheTargetTimeOfEachCategoryIsTheOneOfTheEnum(): void
    {
        foreach (MtsCategory::cases() as $category) {
            $target = $category->physicianContactTargetMinutes();
            $at = static fn (int $minutes): string => new \DateTimeImmutable('2026-10-12 10:00')->modify(\sprintf('+%d minutes', $minutes))->format('Y-m-d H:i');

            self::assertSame('yes', $this->facts($this->visit($category, $at($target)))['physician_within_target'], $category->value);
            self::assertSame('no', $this->facts($this->visit($category, $at($target + 1)))['physician_within_target'], $category->value);
        }
    }

    public function testTheTargetTimeStartsAtTheAssessmentAndNeedsPlausibleTimes(): void
    {
        $target = fn (?string $physician, ?string $assessment = '10:00', ?MtsCategory $category = MtsCategory::Orange): mixed => $this->facts($this->visit($category, $physician, assessment: $assessment))['physician_within_target'];

        self::assertSame('yes', $target('10:25', '10:15'), '10 minutes after the assessment, 25 after the admission');
        self::assertSame('yes', $target('10:05', '10:15'), 'the physician came before the assessment');
        self::assertNull($target('10:05', null));
        self::assertNull($target(null));
        self::assertNull($target('10:05', '10:00', null));
        self::assertNull($target('2026-10-13 10:01'), 'more than 24 hours later');
        self::assertNull($target('2026-10-11 09:59'), 'more than 24 hours earlier');
    }

    /**
     * Only an automatic link that the plausibility bonus decided loses its MTS values. Every encounter has one row.
     */
    public function testMtsValuesAreMissingForAnAutomaticLinkDecidedByThePlausibilityBonus(): void
    {
        $import = $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION);
        $decider = UserFactory::createOne();
        $ids = [];
        foreach ([
            'automatic' => [MatchStatus::AutoAccepted, false],
            'decided by the bonus' => [MatchStatus::AutoAccepted, true],
            'confirmed later' => [MatchStatus::Confirmed, true],
            'only proposed' => [MatchStatus::Proposed, true],
        ] as $case => [$status, $decisive]) {
            $ids[$case] = $this->visit(MtsCategory::Yellow, '10:20', 'thoraxschmerz');
            $this->match($import, $ids[$case], $status, $decisive, $decider);
        }

        $mts = [];
        foreach ($ids as $case => $id) {
            $facts = $this->facts($id);
            $mts[$case] = [$facts['mts_category'], $facts['mts_diagram'], $facts['physician_within_target'], $facts['time_to_physician_class'], $facts['disposition']];
        }

        $complete = ['yellow', 'thoraxschmerz', 'yes', '11_to_30', 'admitted'];
        self::assertSame([
            'automatic' => $complete,
            'decided by the bonus' => [null, null, null, '11_to_30', 'admitted'],
            'confirmed later' => $complete,
            'only proposed' => $complete,
        ], $mts);
        self::assertSame(4, $this->connection()->fetchOne('SELECT COUNT(*) FROM ed_visit_facts'));
    }

    /**
     * Three allocations, all with the same urgency: a yellow visit linked automatically, a yellow visit whose link the
     * bonus decided and one without a visit. "MTS category by urgency" counts only the first (1 of 3); two of the three
     * are linked.
     */
    public function testAnAnalysisByUrgencyLeavesOutLinksDecidedByTheBonus(): void
    {
        $import = $this->encounterImport($this->hospital, 'allocations', ImportType::ALLOCATION);
        $decider = UserFactory::createOne();
        $this->match($import, $this->visit(MtsCategory::Yellow, '10:20', 'thoraxschmerz'), MatchStatus::AutoAccepted, false, $decider);
        $this->match($import, $this->visit(MtsCategory::Yellow, '10:20', 'thoraxschmerz'), MatchStatus::AutoAccepted, true, $decider);
        $this->allocationAt($this->hospital, $import, '11:00');
        EffectiveAssignments::syncFromMatches($this->connection());
        $this->projectAllocations($import);

        self::assertSame(['total' => 3, 'included' => 1], $this->dataBasisOf($this->hospital, 'ed_visit.mts_category', 'urgency'));
        self::assertSame(['yellow' => 1], $this->countAllocationsBy($this->hospital, 'ed_visit.mts_category'));
        self::assertSame(['inpatient' => 2], $this->countAllocationsBy($this->hospital, 'ed_visit.case_status'));
        self::assertSame(['linked' => 2, 'not_linked' => 1], $this->countAllocationsBy($this->hospital, 'ed_visit.linkage'));
    }

    public function testEveryLabelIsTranslated(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);

        $missing = [];
        foreach (EdVisitFactSources::factSources()[0]->dimensions as $dimension) {
            foreach ([$dimension->label, ...array_column($dimension->buckets, 'label')] as $label) {
                self::assertInstanceOf(TranslatableMessage::class, $label);
                foreach (['en', 'de'] as $locale) {
                    if (!$translator->getCatalogue($locale)->defines($label->getMessage(), (string) $label->getDomain())) {
                        $missing[] = $locale.' '.$label->getMessage();
                    }
                }
            }
        }

        self::assertSame([], $missing);
    }

    private function visit(?MtsCategory $category, ?string $physician, ?string $diagram = null, ?string $assessment = '10:00'): int
    {
        $at = static fn (?string $time): ?\DateTimeImmutable => null === $time ? null : new \DateTimeImmutable(5 === \strlen($time) ? '2026-10-12 '.$time : $time);
        ++$this->visit;
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $this->hospital,
            import: $this->visits,
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'fact|'.$this->visit),
            caseKey: hash('sha256', 'fact-case|'.$this->visit),
            age: 70,
            gender: Gender::Female,
            times: new EncounterTimes(edAdmissionAt: $at('10:00'), firstAssessmentContactAt: $at($assessment), firstPhysicianAt: $at($physician)),
            caseStatus: null === $diagram ? null : CaseStatus::Inpatient,
            triage: new Triage($category, $diagram),
            disposition: null === $diagram ? new EncounterDisposition() : new EncounterDisposition(Disposition::Admitted, CareLevel::Icu),
        ));
        self::assertNotNull($id);

        return $id;
    }

    private function match(Import $import, int $encounterId, MatchStatus $status, bool $decisive, User $decider): void
    {
        $em = $this->encounterEntityManager();
        $allocation = $em->find(Allocation::class, $this->allocationAt($this->hospital, $import, '10:00')->getId());
        $encounter = $em->find(Encounter::class, $encounterId);
        self::assertInstanceOf(Allocation::class, $allocation);
        self::assertInstanceOf(Encounter::class, $encounter);

        $match = new EncounterMatch($allocation, $encounter, MatchStatus::Confirmed === $status ? MatchStatus::AutoAccepted : $status, AnchorSource::Admission, 0, new \DateTimeImmutable('2026-10-12 12:00'), 0.95, 9, pass: 2, matcherVersion: '1.2.0', plausibilityDecisive: $decisive);
        if ($status->isManual()) {
            $match->decide($status, $em->getReference(User::class, (int) $decider->getId()), new \DateTimeImmutable('2026-10-12 13:00'));
        }
        $em->persist($match);
        $em->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(int $encounterId): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM ed_visit_facts WHERE encounter_id = ?', [$encounterId]);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
