<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Http\Controller\Glossary;

use App\Allocation\Application\Explore\DataCatalog\DataCatalog;
use Cois\Plugin\EdVisit\UI\Glossary\MtsGlossaryFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * MTS glossary in the help (#1056): categories, presentation diagrams and indicators. Definitions for
 * every registered user (`^/help/glossary` access rule, #1541); counts only for users with encounter access, for
 * their hospitals (ADR 028). Each section links to the catalog variables that store its codes, if the user may
 * open the data catalog and see them (#1507).
 */
#[IsGranted('ROLE_USER')]
final class ShowMtsGlossaryController extends AbstractController
{
    public function __construct(
        private readonly MtsGlossaryFactory $glossaryFactory,
        private readonly DataCatalog $dataCatalog,
    ) {
    }

    #[Route('/help/glossary/mts', name: 'app_help_glossary_mts', methods: ['GET'], priority: 20)]
    public function __invoke(): Response
    {
        return $this->render('@EdVisit/glossary/mts.html.twig', [
            ...$this->glossaryFactory->overview(),
            'catalog_usages' => $this->dataCatalog->glossaryUsages('app_help_glossary_mts'),
        ]);
    }
}
