<?php

declare(strict_types=1);

namespace App\Content\UI\Http\Controller;

use App\Content\Application\Dashboard\DashboardMetricsService;
use App\Content\Application\Page\PageNavigationProvider;
use App\Content\Application\Page\PageTranslationResolver;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Enum\PageKey;
use App\Content\Infrastructure\Repository\PostRepository;
use App\Onboarding\Application\OnboardingProgressService;
use App\Onboarding\Application\OnboardingStepCatalog;
use App\Onboarding\Application\WhatsNew\WhatsNewService;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DefaultController extends AbstractController
{
    public function __construct(
        private readonly DashboardMetricsService $dashboardMetricsService,
        private readonly PostRepository $postRepository,
        private readonly OnboardingProgressService $onboardingProgressService,
        private readonly OnboardingStepCatalog $onboardingStepCatalog,
        private readonly WhatsNewService $whatsNewService,
        private readonly PageNavigationProvider $pageNavigationProvider,
        private readonly PageTranslationResolver $pageTranslationResolver,
    ) {
    }

    #[Route('/', name: 'app_default')]
    public function index(Request $request): Response
    {
        if (!$this->isGranted('ROLE_USER')) {
            return $this->showHomepage($request->getLocale());
        }

        $user = $this->getUser();
        $onboardingCard = $user instanceof User
            ? $this->onboardingProgressService->buildCardForUser($user)
            : null;
        // Decides the first action tile for participants (#1483).
        $clinicAccess = $user instanceof User && $this->isGranted('ROLE_PARTICIPANT')
            ? $this->onboardingStepCatalog->resolveClinicAccessState($user)
            : null;

        $metrics = $this->dashboardMetricsService->get();

        return $this->render('@Content/dashboard/dashboard.html.twig', [
            'metrics' => $metrics,
            'recentPosts' => $this->postRepository->findPublishedForIndex(5, pinnedFirst: true),
            'onboardingCard' => $onboardingCard,
            'clinicAccess' => $clinicAccess,
            // What a release brings for accounts older than the update (#1485).
            'whatsNewCard' => $user instanceof User ? $this->whatsNewService->buildCardForUser($user) : null,
        ]);
    }

    private function showHomepage(string $locale): Response
    {
        $page = $this->pageNavigationProvider->getPageByKey(PageKey::Home);
        if ($page instanceof Page) {
            return $this->render('@Content/page/home.html.twig', [
                'translation' => $this->pageTranslationResolver->resolveForDisplay($page, $locale),
            ]);
        }

        $metrics = $this->dashboardMetricsService->get();

        return $this->render('@Content/public/home.html.twig', [
            'userCount' => $metrics->value('users'),
            'hospitalCount' => $metrics->value('hospitals'),
            'importCount' => $metrics->value('imports'),
            'allocationCount' => $metrics->value('allocations'),
        ]);
    }
}
