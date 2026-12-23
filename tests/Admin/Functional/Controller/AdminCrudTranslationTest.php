<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageTranslationFactory;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * #1121, #1304: choice values and status badges show their German label for a German admin. The German titles and
 * field labels of every CRUD controller are checked without HTTP in CrudGermanLabelsTest (#2817).
 */
#[ResetDatabase]
final class AdminCrudTranslationTest extends WebTestCase
{
    public function testRawIndicationListShowsTheTranslatedReviewStatus(): void
    {
        $client = $this->germanAdmin();
        IndicationRawFactory::createOne(['reviewStatus' => IndicationRawReviewStatus::NeedsReview]);

        $crawler = $client->request(Request::METHOD_GET, '/admin/indication-raw');

        self::assertResponseIsSuccessful();
        self::assertSame('Wartet auf Freigabe', trim($crawler->filter('td[data-column="reviewStatus"] .badge')->text()));
    }

    /**
     * #1304: choice values show their German label on the detail page instead of the hard-coded English one.
     *
     * @return iterable<string, array{string, \Closure(): object, list<string>}>
     */
    public static function choiceValueProvider(): iterable
    {
        $clinical = ['gender' => AllocationGender::FEMALE, 'transportType' => AllocationTransportType::AIR, 'urgency' => AllocationUrgency::OUTPATIENT];
        $clinicalLabels = ['Weiblich', 'Luft', 'SK3 (Ambulante Versorgung)'];

        yield 'allocation' => ['allocation', static fn (): object => self::withReferenceData(static fn (): object => AllocationFactory::createOne($clinical)), $clinicalLabels];
        yield 'mci case' => ['mci-case', static fn (): object => self::withReferenceData(static fn (): object => MciCaseFactory::createOne($clinical)), $clinicalLabels];
        yield 'feedback' => ['feedback', self::feedback(...), ['Offen', 'Fehler']];
        yield 'feedback quarantine' => ['feedback-quarantine', static fn (): object => self::persist(self::feedback()->quarantine(['manual'], null, null, new \DateTimeImmutable('2026-11-10 08:00:00'))), ['Fehler']];
        yield 'monthly reminder dispatch' => ['monthly-reminder-dispatch', self::reminderDispatch(...), ['Administrator', 'In Warteschlange']];
        yield 'user' => ['user', static fn (): object => UserFactory::new()->asAdmin()->create(['locale' => 'de']), ['Deutsch', 'Administrator']];
        yield 'page translation' => ['page-translation', static fn (): object => PageTranslationFactory::createOne(['status' => PageTranslation::STATUS_DRAFT]), ['Entwurf']];
    }

    /**
     * @param \Closure(): object $create
     * @param list<string>       $expected
     */
    #[DataProvider('choiceValueProvider')]
    public function testDetailShowsGermanChoiceValues(string $slug, \Closure $create, array $expected): void
    {
        $client = $this->germanAdmin();
        $entity = $create();
        self::assertTrue(method_exists($entity, 'getId'));

        $crawler = $client->request(Request::METHOD_GET, '/admin/'.$slug.'/'.$entity->getId());

        self::assertResponseIsSuccessful();
        $values = implode(' | ', $crawler->filter('.field-value')->each(static fn ($value): string => trim($value->text())));
        self::assertSame($expected, array_values(array_filter($expected, static fn (string $label): bool => str_contains($values, $label))), $values);
    }

    /**
     * Allocation and MCI factories pick random existing reference data; one of each is enough.
     *
     * @param \Closure(): object $create
     */
    private static function withReferenceData(\Closure $create): object
    {
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatchArea]);
        ImportFactory::createOne(['hospital' => $hospital]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();
        InfectionFactory::createOne();
        SecondaryTransportFactory::createOne();
        IndicationRawFactory::createOne();
        IndicationNormalizedFactory::createOne();

        return $create();
    }

    private static function feedback(): Feedback
    {
        return self::persist(new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage('Chart is empty')
            ->setPageUrl('https://example.test/statistics'));
    }

    private static function reminderDispatch(): MonthlyReminderDispatch
    {
        $hospital = HospitalFactory::createOne([
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
        ]);

        return self::persist(new MonthlyReminderDispatch(
            $hospital,
            '2026-10',
            MonthlyReminderTrigger::Admin->value,
            new \DateTimeImmutable('2026-11-01 08:00:00'),
            recipientId: 1,
        ));
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private static function persist(object $entity): object
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($entity);
        $entityManager->flush();

        return $entity;
    }

    private function germanAdmin(): KernelBrowser
    {
        // One request per test: loginUser() fills the token storage only for the next request, and the locale listener
        // reads the user from it before the firewall runs.
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'german-admin', 'locale' => 'de']));

        return $client;
    }
}
