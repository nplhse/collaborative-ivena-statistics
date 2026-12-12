<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Onboarding;

use App\Onboarding\Application\Overview\OnboardingOverviewService;
use App\Onboarding\Application\Overview\OnboardingProgressStatus;
use App\Onboarding\Application\Overview\ParticipantOnboardingDetail;
use App\Onboarding\Application\Overview\ParticipantOnboardingOverview;
use App\Onboarding\Application\WhatsNew\WhatsNewOverviewService;
use App\Onboarding\Domain\Entity\WhatsNewRelease;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Onboarding overview (#2476), two tabs: how far the participants got in the onboarding, with the rules of the
 * dashboard card (searchable, filterable, paginated list and a detail page per account), and per release who the
 * "What's new for you" card reached, who opened an item and who hid it. For administrators only; nothing here
 * changes a number shown to users.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/users/onboarding', name: 'users_onboarding')]
final class OnboardingOverviewController extends AbstractController
{
    /** Rows per page, as in the EasyAdmin lists. */
    public const int PAGE_SIZE = 20;

    public const string TAB_PROGRESS = 'progress';

    public const string TAB_WHATS_NEW = 'whats-new';

    public function __construct(
        private readonly OnboardingOverviewService $onboardingOverview,
        private readonly WhatsNewOverviewService $whatsNewOverview,
    ) {
    }

    #[AdminRoute(path: '/', name: 'index', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $tab = self::TAB_WHATS_NEW === $request->query->getString('tab') ? self::TAB_WHATS_NEW : self::TAB_PROGRESS;
        $status = OnboardingProgressStatus::tryFrom($request->query->getString('status'));
        $step = OnboardingStepKey::tryFrom($request->query->getString('step'));
        $search = trim($request->query->getString('query'));
        $sort = $request->query->getString('sort');
        if (!\in_array($sort, ParticipantOnboardingOverview::SORTS, true)) {
            $sort = 'registered';
        }

        $descending = 'asc' !== $request->query->getString('direction', 'desc');
        $participants = $this->onboardingOverview->participants();
        $rows = $participants->rows($status, $step, $search, $sort, $descending);
        $lastPage = max(1, (int) ceil(\count($rows) / self::PAGE_SIZE));
        $page = min(max(1, $request->query->getInt('page', 1)), $lastPage);

        $releases = $this->whatsNewOverview->installedReleases();
        $release = $this->selectedRelease($releases, $request->query->getString('release'));

        return $this->render('@Admin/user/onboarding/index.html.twig', [
            'tab' => $tab,
            'participants' => $participants,
            'rows' => \array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
            'row_count' => \count($rows),
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
            'status' => $status,
            'statuses' => OnboardingProgressStatus::cases(),
            'step' => $step,
            'search' => $search,
            'sort' => $sort,
            'descending' => $descending,
            'releases' => $releases,
            'whats_new' => $release instanceof WhatsNewRelease ? $this->whatsNewOverview->forRelease($release) : null,
        ]);
    }

    #[AdminRoute(path: '/{id}', name: 'detail', options: ['methods' => ['GET'], 'requirements' => ['id' => '\d+']])]
    public function detail(int $id): Response
    {
        $detail = $this->onboardingOverview->participant($id);
        if (!$detail instanceof ParticipantOnboardingDetail) {
            throw new NotFoundHttpException('Account not found.');
        }

        return $this->render('@Admin/user/onboarding/detail.html.twig', [
            'detail' => $detail,
            'releases' => $this->whatsNewOverview->forUser($id),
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
