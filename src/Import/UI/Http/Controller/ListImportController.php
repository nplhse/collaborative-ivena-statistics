<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Controller;

use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Import\Application\Quality\RejectReasonFilter;
use App\Import\Application\Service\ImportListAccess;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Query\ImportBatchProgressQuery;
use App\Import\Infrastructure\Query\ListImportsQuery;
use App\Import\Infrastructure\Security\Voter\ImportCreateVoter;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use App\Import\UI\Http\DTO\ListImportQueryParametersDTO;
use App\Import\UI\Twig\ImportListColumns;
use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Shared\UI\Http\DataTablePreferenceQueryState;
use App\Shared\UI\Twig\DataTable\DataTableBulkAction;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Pagination\PaginationInterface;
use Symfony\UX\Pagination\PaginatorInterface;

#[Route('/import', name: 'app_import_index')]
#[IsGranted('ROLE_PARTICIPANT')]
final class ListImportController extends AbstractController
{
    public function __construct(
        private readonly ListImportsQuery $listImportsQuery,
        private readonly HospitalRepository $hospitalRepository,
        private readonly ImportListAccess $importListAccess,
        private readonly PaginatorInterface $paginator,
        private readonly ImportBatchProgressQuery $batchProgressQuery,
        private readonly TranslatorInterface $translator,
        private readonly ImportListColumns $columns,
        private readonly DataTablePreferenceService $dataTablePreferences,
    ) {
    }

    public function __invoke(
        Request $request,
        #[MapQueryString] ListImportQueryParametersDTO $query,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedException('You must be logged in to view imports.');
        }

        $schema = $this->columns->preferenceSchema();
        $queryPreferences = DataTablePreferenceQueryState::fromRequest($request);
        $preferences = $this->dataTablePreferences->resolve(
            $user,
            $schema,
            $queryPreferences->visibleColumns,
            $queryPreferences->columnOrder,
            $queryPreferences->pageSize,
        );
        // An explicit limit wins (shared links); otherwise the user's saved page size applies.
        $perPage = $request->query->has('limit') ? $query->limit : $preferences->pageSize;

        $paginator = $this->paginator
            ->query($this->listImportsQuery->listQuery($user, $query))
            ->perPage(max(1, $perPage))
            ->paginate();

        $bulkSelectableIds = $this->bulkSelectableIds($paginator);

        return $this->render('@Import/index.html.twig', [
            'paginator' => $paginator,
            'pagination_route' => 'app_import_index',
            'search' => $query->search,
            'sortBy' => $query->sortBy,
            'orderBy' => $query->orderBy,
            'importColumns' => ImportListColumns::columns(),
            'importPreferences' => $preferences,
            'importPreferenceKey' => $schema->key,
            'filters' => $query,
            'activeFilterCount' => $this->countActiveFilters($query),
            'hospitals' => $this->hospitalRepository->findAccessibleHospitalSummaries($user),
            'owners' => $this->importListAccess->resolveOwnerChoices($user),
            'statuses' => ImportStatus::cases(),
            'types' => $this->listImportsQuery->visibleTypes($user),
            // Same check as the upload form (#1351): at least one type for at least one hospital.
            'canImport' => $this->isGranted(ImportCreateVoter::CREATE),
            'bulkActions' => [] === $bulkSelectableIds ? [] : $this->bulkActions(),
            'bulkSelectableIds' => $bulkSelectableIds,
            'batch' => $query->batch,
            'batchProgress' => null === $query->batch ? null : $this->batchProgressQuery->forUser($query->batch, $user),
        ]);
    }

    /**
     * Rows the user may change; the bulk endpoint checks every id again.
     *
     * @param PaginationInterface<mixed> $paginator
     *
     * @return list<int>
     */
    private function bulkSelectableIds(PaginationInterface $paginator): array
    {
        $ids = [];
        foreach ($paginator->getItems() as $import) {
            if (!$import instanceof Import) {
                continue;
            }

            $id = $import->getId();
            if (null !== $id && $this->isGranted(ImportVoter::DELETE, $import)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @return list<DataTableBulkAction>
     */
    private function bulkActions(): array
    {
        return [
            new DataTableBulkAction(
                name: BulkImportActionController::ACTION_REPROCESS,
                label: $this->trans('import.bulk.reprocess.label'),
                icon: 'tabler:refresh',
                confirmTitleOne: $this->trans('import.bulk.reprocess.confirm_title.one'),
                confirmTitleOther: $this->trans('import.bulk.reprocess.confirm_title.other', ['count' => '%count%']),
                confirmMessage: $this->trans('import.bulk.reprocess.confirm_message'),
                confirmLabel: $this->trans('import.bulk.reprocess.confirm'),
            ),
            new DataTableBulkAction(
                name: BulkImportActionController::ACTION_DELETE,
                label: $this->trans('import.bulk.delete.label'),
                icon: 'tabler:trash',
                variant: 'outline-danger',
                confirmTitleOne: $this->trans('import.bulk.delete.confirm_title.one'),
                confirmTitleOther: $this->trans('import.bulk.delete.confirm_title.other', ['count' => '%count%']),
                confirmMessage: $this->trans('import.bulk.delete.confirm_message'),
                confirmLabel: $this->trans('import.bulk.delete.confirm'),
                confirmVariant: 'danger',
            ),
        ];
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'import');
    }

    private function countActiveFilters(ListImportQueryParametersDTO $query): int
    {
        $count = 0;
        $filterFields = ['search', 'hospitalId', 'ownerId', 'status', 'type', 'periodFrom', 'periodUntil'];

        foreach ($filterFields as $field) {
            $value = $query->{$field} ?? null;
            if (null !== $value && '' !== $value) {
                ++$count;
            }
        }

        if (!$query->isDefaultCreatedFrom()) {
            ++$count;
        }

        if (!$query->isDefaultCreatedUntil()) {
            ++$count;
        }

        if (null !== $query->batch) {
            ++$count;
        }

        if ($query->rejectReasonFilter() instanceof RejectReasonFilter) {
            ++$count;
        }

        return $count;
    }
}
