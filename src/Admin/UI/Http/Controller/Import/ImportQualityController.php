<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Import;

use App\Admin\UI\Http\Controller\Assignment\AssignmentAliasCrudController;
use App\Admin\UI\Http\Controller\Assignment\AssignmentCrudController;
use App\Admin\UI\Http\Controller\Department\DepartmentAliasCrudController;
use App\Admin\UI\Http\Controller\Department\DepartmentCrudController;
use App\Admin\UI\Http\Controller\DispatchArea\DispatchAreaCrudController;
use App\Admin\UI\Http\Controller\Infection\InfectionAliasCrudController;
use App\Admin\UI\Http\Controller\Infection\InfectionCrudController;
use App\Admin\UI\Http\Controller\Occasion\OccasionAliasCrudController;
use App\Admin\UI\Http\Controller\Occasion\OccasionCrudController;
use App\Admin\UI\Http\Controller\SecondaryTransport\SecondaryTransportCrudController;
use App\Admin\UI\Http\Controller\Speciality\SpecialityAliasCrudController;
use App\Admin\UI\Http\Controller\Speciality\SpecialityCrudController;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Import\Application\DTO\Quality\ImportQualityScope;
use App\Import\Application\Quality\ImportQualityPeriod;
use App\Import\Application\Quality\RejectReasonFilter;
use App\Import\Application\Service\ImportBulkReprocessService;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Query\ImportQualityQuery;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use App\Import\UI\Http\ImportBulkActionFlashes;
use App\Shared\Domain\DatabaseId;
use App\User\Domain\Entity\User;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Import quality (#2113): the most frequent rejection reasons with their values,
 * new reasons, and per reason the affected imports with "Create", "Affected imports" and "Reprocess all affected
 * imports". For administrators only; nothing here feeds the statistics, the data quality drawer or the score.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/operations/import-quality', name: 'operations_import_quality')]
final class ImportQualityController extends AbstractController
{
    public const string CSRF_REPROCESS = 'import_quality_reprocess';

    /** Query parameter the catalog CRUDs read to prefill the name of a new entry. */
    public const string PREFILL_NAME = 'prefillName';

    /**
     * Catalog CRUDs a rejected value can be added to, by field.
     *
     * @var array<string, class-string>
     */
    private const array CATALOG_CRUDS = [
        'department' => DepartmentCrudController::class,
        'speciality' => SpecialityCrudController::class,
        'dispatchArea' => DispatchAreaCrudController::class,
        'assignment' => AssignmentCrudController::class,
        'occasion' => OccasionCrudController::class,
        'secondaryTransport' => SecondaryTransportCrudController::class,
        'infection' => InfectionCrudController::class,
    ];

    /**
     * CRUDs that add a rejected value as an alias of an existing entry, by field.
     *
     * @var array<string, class-string>
     */
    private const array ALIAS_CRUDS = [
        'department' => DepartmentAliasCrudController::class,
        'speciality' => SpecialityAliasCrudController::class,
        'assignment' => AssignmentAliasCrudController::class,
        'occasion' => OccasionAliasCrudController::class,
        'infection' => InfectionAliasCrudController::class,
    ];

    public function __construct(
        private readonly ImportQualityQuery $query,
        private readonly HospitalRepository $hospitalRepository,
        private readonly ImportBulkReprocessService $reprocessService,
        private readonly TranslatorInterface $translator,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[AdminRoute(path: '/', name: 'index', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $scope = $this->scope($request->query->getString('period'), $request->query->getString('hospital'));
        $hospitals = $this->hospitalRepository->findIdNameMap();
        asort($hospitals, \SORT_NATURAL | \SORT_FLAG_CASE);

        return $this->render('@Admin/operations/import_quality/index.html.twig', [
            'report' => $this->query->report($scope),
            'scope' => $scope,
            'periods' => ImportQualityPeriod::cases(),
            'hospitals' => $hospitals,
            'catalog_cruds' => self::CATALOG_CRUDS,
            'alias_cruds' => self::ALIAS_CRUDS,
            'prefill_parameter' => self::PREFILL_NAME,
        ]);
    }

    /**
     * Queues every import of the period with this reason (and value) as one batch run, through the same service
     * and voter checks as the bulk action of the import list.
     */
    #[AdminRoute(path: '/reprocess', name: 'reprocess', options: ['methods' => ['POST']])]
    public function reprocess(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_REPROCESS, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $filter = RejectReasonFilter::fromParameters(
            $request->request->getString('field'),
            $request->request->getString('reason'),
            $request->request->getString('value'),
        );
        if (!$filter instanceof RejectReasonFilter) {
            throw new BadRequestHttpException('Field and reason are required.');
        }

        $period = $request->request->getString('period');
        $hospital = $request->request->getString('hospital');
        $importIds = $this->query->importIdsWithReason($this->scope($period, $hospital), $filter);
        if ([] === $importIds) {
            $this->addFlash('warning', new TranslatableMessage('import_quality.flash.nothing_to_reprocess', domain: 'admin'));

            return $this->redirectToIndex($period, $hospital);
        }

        $result = $this->reprocessService->reprocess(
            $importIds,
            $user->getId(),
            fn (Import $import): bool => $this->isGranted(ImportVoter::DELETE, $import),
            fn (Import $import): bool => $this->isGranted(ImportVoter::REPROCESS, $import),
        );
        foreach (ImportBulkActionFlashes::for($this->translator, $result, 'flash.import.bulk.reprocess_queued') as $flash) {
            $this->addFlash($flash['type'], $flash['message']);
        }

        return null === $result->batchRunId
            ? $this->redirectToIndex($period, $hospital)
            : $this->redirectToRoute('app_import_index', ['batch' => $result->batchRunId]);
    }

    private function scope(string $period, string $hospital): ImportQualityScope
    {
        return ImportQualityScope::forPeriod(
            ImportQualityPeriod::fromQuery($period),
            $this->clock->now(),
            DatabaseId::fromInput($hospital),
        );
    }

    private function redirectToIndex(string $period, string $hospital): RedirectResponse
    {
        return $this->redirect($this->adminUrlGenerator
            ->setRoute('app_admin_dashboard_operations_import_quality_index', array_filter(
                ['period' => $period, 'hospital' => $hospital],
                static fn (string $value): bool => '' !== $value,
            ))
            ->generateUrl());
    }
}
