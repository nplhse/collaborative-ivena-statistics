<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Http\Controller\DataPrep;

use App\Encounter\Application\Contract\DepartmentCatalogInterface;
use Cois\Plugin\EdVisit\Domain\Enum\CareLevel;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use Cois\Plugin\EdVisit\UI\DataPrep\EdVisitDataPrepContribution;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Local map page of the data preparation tool (#1130, moved into the plugin in #2737): format, allowed values,
 * example, template download and the department names the import resolves. The hospital's own codes are entered
 * in the tool, never here (ADR 026).
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ShowLocalMapController extends AbstractController
{
    public const string ROUTE = 'app_tools_data_prep_local_map_help';

    public function __construct(
        private readonly DepartmentCatalogInterface $departmentCatalog,
        private readonly EdVisitDataPrepContribution $contribution,
    ) {
    }

    #[Route('/tools/data-prep/local-map', name: self::ROUTE, methods: ['GET'])]
    public function __invoke(): Response
    {
        $example = file_get_contents($this->contribution->localMap()->exampleFile);
        if (false === $example) {
            throw new \RuntimeException('Cannot read the example local map.');
        }

        return $this->render('@EdVisit/data_prep/local_map.html.twig', [
            'department_names' => $this->departmentCatalog->uniqueNames(),
            'care_levels' => CareLevel::cases(),
            'dispositions' => Disposition::cases(),
            'care_level_dispositions' => [Disposition::Admitted, Disposition::TransferredExternal],
            'local_map_example' => $example,
        ]);
    }
}
