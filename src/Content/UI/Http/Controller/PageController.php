<?php

declare(strict_types=1);

namespace App\Content\UI\Http\Controller;

use App\Content\Application\Help\HelpNavigation;
use App\Content\Application\Page\PageAccessChecker;
use App\Content\Application\Page\PageLocaleAlternateLinkBuilder;
use App\Content\Application\Page\PageNavigationTreeProvider;
use App\Content\Application\Page\PageSidebarDataProvider;
use App\Content\Application\Page\PageTableOfContentsBuilder;
use App\Content\Application\Page\PageTranslationResolver;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Repository\PageTranslationRepository;
use App\Content\UI\Twig\HomepageRenderer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PageController extends AbstractController
{
    public function __construct(
        private readonly PageTranslationRepository $pageTranslationRepository,
        private readonly PageAccessChecker $pageAccessChecker,
        private readonly PageSidebarDataProvider $pageSidebarDataProvider,
        private readonly PageTranslationResolver $pageTranslationResolver,
        private readonly PageLocaleAlternateLinkBuilder $pageLocaleAlternateLinkBuilder,
        private readonly PageTableOfContentsBuilder $pageTableOfContentsBuilder,
        private readonly TranslatorInterface $translator,
        private readonly HelpNavigation $helpNavigation,
        private readonly HomepageRenderer $homepageRenderer,
    ) {
    }

    #[Route('/{path}', name: 'app_page_show', requirements: ['path' => \Symfony\Component\Routing\Requirement\Requirement::CATCH_ALL], methods: ['GET'], priority: -200)]
    public function show(string $path, Request $request): Response
    {
        $normalizedPath = '/'.trim($path, '/');
        $translation = $this->pageTranslationRepository->findPublishedByPath($normalizedPath);

        if (!$translation instanceof PageTranslation) {
            throw $this->createNotFoundException();
        }

        $page = $translation->getPage();
        if (!$page instanceof Page) {
            throw $this->createNotFoundException();
        }

        if (!$this->pageAccessChecker->canView($page, $translation)) {
            throw $this->createAccessDeniedException($this->translator->trans('error.page.auth_required', [], 'errors'));
        }

        // The homepage has one address, `/` (#433). Administrators see the dashboard there, so they check it at its own path.
        if ($page->isHomepage()) {
            if (!$this->isGranted('ROLE_ADMIN')) {
                throw $this->createNotFoundException();
            }

            return $this->render('@Content/page/home.html.twig', [
                'homepage' => $this->homepageRenderer->render($translation),
                'translation' => $translation,
            ]);
        }

        $localeSwitchTargets = $this->pageLocaleAlternateLinkBuilder->localeSwitchTargets(
            $this->pageLocaleAlternateLinkBuilder->build($page, $translation),
        );

        $siblingRedirect = $this->redirectToRequestLocaleSibling($request, $translation, $normalizedPath, $localeSwitchTargets);
        if ($siblingRedirect instanceof RedirectResponse) {
            return $siblingRedirect;
        }

        $request->attributes->set(PageNavigationTreeProvider::CURRENT_PAGE_ATTRIBUTE, $page->getId());
        $request->attributes->set('locale_switch_targets', $localeSwitchTargets);

        // Help pages (#596) always show their outline and use the help sidebar instead of the latest posts.
        $inHelp = $page->isInHelp();
        $tableOfContents = $this->pageTableOfContentsBuilder->build(
            $translation->getContent(),
            $inHelp || $translation->isShowToc(),
        );
        $pageId = $page->getId();

        return $this->render('@Content/page/show.html.twig', [
            'page' => $page,
            'translation' => $translation,
            'content' => $tableOfContents->content,
            'toc' => $tableOfContents->isEmpty() ? [] : $tableOfContents->items,
            'breadcrumbItems' => $this->buildBreadcrumbItems($page, $translation),
            'help' => $inHelp,
            'help_neighbours' => $page->isHelpArticle() && null !== $pageId ? $this->helpNavigation->neighbours($pageId) : null,
            ...($inHelp ? [] : $this->pageSidebarDataProvider->getData()),
        ]);
    }

    /**
     * Opening a page via the path of another locale redirects to the published sibling in the
     * request locale, so article, navigation and UI share one language (#993). Without such a
     * sibling the requested translation is shown as before.
     *
     * The redirect is temporary (302): the target depends on the visitor's locale (user setting,
     * cookie or Accept-Language), so the requested URL itself stays valid and must not be cached
     * as permanently moved. The target translation has the request locale, so it never redirects
     * again.
     *
     * @param array<string, string> $localeSwitchTargets locale => path of published, viewable translations
     */
    private function redirectToRequestLocaleSibling(
        Request $request,
        PageTranslation $translation,
        string $normalizedPath,
        array $localeSwitchTargets,
    ): ?RedirectResponse {
        $requestLocale = $request->getLocale();
        if ($translation->getLocale() === $requestLocale) {
            return null;
        }

        $targetPath = $localeSwitchTargets[$requestLocale] ?? null;
        if (null === $targetPath || $targetPath === $normalizedPath) {
            return null;
        }

        $targetUrl = $this->generateUrl('app_page_show', ['path' => trim($targetPath, '/')]);
        $queryString = $request->getQueryString();
        if (null !== $queryString) {
            $targetUrl .= '?'.$queryString;
        }

        return $this->redirect($targetUrl, Response::HTTP_FOUND);
    }

    /**
     * @return list<array{label: string, path?: string}>
     */
    private function buildBreadcrumbItems(Page $page, PageTranslation $translation): array
    {
        $locale = $translation->getLocale() ?? $this->pageTranslationResolver->getContentDefaultLocale();

        /** @var list<Page> $trail */
        $trail = [];
        $current = $page;
        while ($current instanceof Page) {
            $trail[] = $current;
            $current = $current->getParent();
        }
        $trail = array_reverse($trail);

        $items = [];
        $lastIndex = \count($trail) - 1;
        foreach ($trail as $index => $trailPage) {
            $displayTranslation = $this->pageTranslationResolver->resolveForDisplay($trailPage, $locale);
            $title = $displayTranslation?->getTitle() ?? '';
            if ('' === $title) {
                $title = $this->translator->trans('page.breadcrumb.untitled', [], 'content');
            }

            if ($index === $lastIndex) {
                $items[] = ['label' => $title];

                continue;
            }

            $ancestorTranslation = $trailPage->translation($locale);
            $pathSegment = trim($ancestorTranslation?->getPath() ?? '', '/');
            $item = ['label' => $title];
            if ('' !== $pathSegment) {
                $item['path'] = $this->generateUrl('app_page_show', ['path' => $pathSegment]);
            }
            $items[] = $item;
        }

        return $items;
    }
}
