<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Onboarding;

use App\Onboarding\Application\Overview\OnboardingOverviewService;
use App\Onboarding\Application\Overview\OnboardingProgressStatus;
use App\Onboarding\Application\Overview\ParticipantOnboardingOverview;
use App\Onboarding\Application\WhatsNew\WhatsNewOverviewService;
use App\Onboarding\Domain\Entity\WhatsNewRelease;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Onboarding overview (#2476): how far the participants got in the onboarding, with the rules of the dashboard card,
 * and per release who the "What's new for you" card reached, who opened an item and who hid it. Replaces the list of
 * single onboarding steps. For administrators only; nothing here changes a number shown to users.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/users/onboarding', name: 'users_onboarding')]
final class OnboardingOverviewController extends AbstractController
{
    public function __construct(
        private readonly OnboardingOverviewService $onboardingOverview,
        private readonly WhatsNewOverviewService $whatsNewOverview,
    ) {
    }

    #[AdminRoute(path: '/', name: 'index', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $status = OnboardingProgressStatus::tryFrom($request->query->getString('status'));
        $sort = $request->query->getString('sort');
        if (!\in_array($sort, ParticipantOnboardingOverview::SORTS, true)) {
            $sort = 'registered';
        }

        $descending = 'asc' !== $request->query->getString('direction', 'desc');
        $participants = $this->onboardingOverview->participants();

        $releases = $this->whatsNewOverview->installedReleases();
        $release = $this->selectedRelease($releases, $request->query->getString('release'));

        return $this->render('@Admin/user/onboarding/index.html.twig', [
            'participants' => $participants,
            'rows' => $participants->rows($status, $sort, $descending),
            'status' => $status,
            'statuses' => OnboardingProgressStatus::cases(),
            'sort' => $sort,
            'descending' => $descending,
            'releases' => $releases,
            'whats_new' => $release instanceof WhatsNewRelease ? $this->whatsNewOverview->forRelease($release) : null,
        ]);
    }

    /**
     * @param list<WhatsNewRelease> $releases newest first
     */
    private function selectedRelease(array $releases, string $releaseKey): ?WhatsNewRelease
    {
        foreach ($releases as $release) {
            if ($release->getReleaseKey() === $releaseKey) {
                return $release;
            }
        }

        return $releases[0] ?? null;
    }
}
