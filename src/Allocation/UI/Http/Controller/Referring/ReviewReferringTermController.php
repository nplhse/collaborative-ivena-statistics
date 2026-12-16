<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Referring;

use App\Allocation\Application\Contracts\HospitalCatalogReaderInterface;
use App\Allocation\Application\Contracts\ReferringReviewReaderInterface;
use App\Allocation\Application\FreeText\Referring\HospitalCatalog;
use App\Allocation\Application\FreeText\Review\ReferringReviewService;
use App\Allocation\Application\Security\ReferringReviewAttribute;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\Allocation\UI\Form\ReferringReviewType;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Decision page of the referring hospital review (ADR 054, section 7), in the layout shared by the review tools
 * (#1402): the term with its decision on the left, how its allocations resolve now on the right, the action bar below.
 */
#[IsGranted(ReferringReviewAttribute::VIEW)]
final class ReviewReferringTermController extends AbstractController
{
    public function __construct(
        private readonly ReferringReviewReaderInterface $query,
        private readonly ReferringReviewScope $scope,
        private readonly ReferringReviewService $reviewService,
        private readonly HospitalCatalogReaderInterface $catalogReader,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/tools/referring-review/{id}', name: 'app_tools_referring_review_item', requirements: ['id' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    public function __invoke(ReferringTerm $term, #[CurrentUser] User $user, Request $request): Response
    {
        $hospitalIds = $this->scope->hospitalIds($user);
        $termId = (int) $term->getId();
        $allocations = $this->query->allocations($termId, $hospitalIds);
        // Owners only see terms of their own allocations; a rejected term has none and is for administrators.
        if (0 === $allocations && null !== $hospitalIds) {
            throw $this->createNotFoundException();
        }

        $search = $this->searchOf($request);
        $resolutions = $this->query->resolutions($termId, $hospitalIds);
        $places = $this->query->places();

        $form = $this->createForm(ReferringReviewType::class, [
            'hospital' => $term->getHospital() ?? $this->proposedHospital($resolutions),
            'place' => $term->getPlace() ?? $this->proposedPlace($term->getTerm(), $places),
        ], ['places' => $places]);
        $form->handleRequest($request);

        $isOpen = !$term->getDecision() instanceof \App\Allocation\Domain\Enum\ReferringTermDecision;
        $editAttribute = $isOpen ? ReferringReviewAttribute::DECIDE : ReferringReviewAttribute::CORRECT;

        if ($form->isSubmitted()) {
            $this->denyAccessUnlessGranted($editAttribute, $term);

            if ($form->isValid() && ($response = $this->decide($form, $term, $isOpen, $hospitalIds, $search)) instanceof RedirectResponse) {
                return $response;
            }
        }

        return $this->render('@Allocation/referring/review_term.html.twig', [
            'term' => $term,
            'form' => $form->createView(),
            'search' => $search,
            'allocations' => $allocations,
            'resolutions' => $resolutions,
            'receiving_hospitals' => $this->query->receivingHospitals($termId, $hospitalIds),
            'sample_allocations' => $this->query->sampleAllocations($termId, $hospitalIds),
            'can_decide' => $this->isGranted($editAttribute, $term),
            'can_correct' => $this->isGranted(ReferringReviewAttribute::CORRECT, $term),
        ]);
    }

    #[Route('/tools/referring-review/{id}/skip', name: 'app_tools_referring_review_skip', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function skip(ReferringTerm $term, #[CurrentUser] User $user, Request $request): RedirectResponse
    {
        return $this->redirectToNext($this->scope->hospitalIds($user), $this->searchOf($request), $term->getId());
    }

    #[Route('/tools/referring-review/start', name: 'app_tools_referring_review_start', methods: ['GET'])]
    public function start(#[CurrentUser] User $user): RedirectResponse
    {
        return $this->redirectToNext($this->scope->hospitalIds($user), null, null);
    }

    /**
     * Applies the clicked decision. An open term goes on to the next open one, a corrected term stays on its page; null
     * when a required choice is missing and the page is shown again with the error.
     *
     * @param FormInterface<array{hospital: Hospital|null, place: string|null}> $form
     * @param list<int>|null                                                    $hospitalIds
     */
    private function decide(FormInterface $form, ReferringTerm $term, bool $isOpen, ?array $hospitalIds, ?string $search): ?RedirectResponse
    {
        $label = ['term' => $term->getTerm()];

        if (!$isOpen && $this->isClicked($form, 'reopen')) {
            $this->reviewService->reopen($term);
            $this->addFlash('success', $this->translator->trans('flash.referring.review.reopened', $label, 'allocation'));
        } elseif ($this->isClicked($form, 'reject')) {
            $this->reviewService->reject($term);
            $this->addFlash('success', $this->translator->trans('flash.referring.review.rejected', $label, 'allocation'));
        } elseif ($this->isClicked($form, 'markPlace')) {
            $place = $form->get('place')->getData();
            if (!\is_string($place) || '' === $place) {
                $form->get('place')->addError(new FormError($this->translator->trans('referring.review.place_required', [], 'allocation')));

                return null;
            }
            $this->reviewService->markAsPlace($term, $place);
            $this->addFlash('success', $this->translator->trans('flash.referring.review.place', [...$label, 'place' => $place], 'allocation'));
        } else {
            $hospital = $form->get('hospital')->getData();
            if (!$hospital instanceof Hospital) {
                $form->get('hospital')->addError(new FormError($this->translator->trans('referring.review.hospital_required', [], 'allocation')));

                return null;
            }
            $this->reviewService->assignHospital($term, $hospital);
            $this->addFlash('success', $this->translator->trans('flash.referring.review.hospital', [...$label, 'hospital' => (string) $hospital->getName()], 'allocation'));
        }

        if ($isOpen) {
            return $this->redirectToNext($hospitalIds, $search, $term->getId());
        }

        return $this->redirectToRoute('app_tools_referring_review_item', array_filter(['id' => $term->getId(), 'search' => $search]));
    }

    /**
     * @param list<array{hospital_id: int|null, hospital_name: string|null, resolved_by: string|null, allocations: int}> $resolutions
     */
    private function proposedHospital(array $resolutions): ?Hospital
    {
        $ids = array_values(array_unique(array_filter(array_column($resolutions, 'hospital_id'), static fn (?int $id): bool => null !== $id)));

        return 1 === \count($ids) ? $this->em->find(Hospital::class, $ids[0]) : null;
    }

    /**
     * The catalog city the term names, when it names exactly one place.
     *
     * @param list<string> $places
     */
    private function proposedPlace(string $term, array $places): ?string
    {
        $place = $this->catalogReader->catalog()->placeOf($term);
        if (null === $place) {
            return null;
        }

        foreach ($places as $city) {
            if (HospitalCatalog::place($city) === $place) {
                return $city;
            }
        }

        return null;
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function redirectToNext(?array $hospitalIds, ?string $search, ?int $afterId): RedirectResponse
    {
        $next = $this->query->nextOpen($hospitalIds, $search, $afterId);
        if (null === $next) {
            $this->addFlash('info', $this->translator->trans('flash.referring.review.no_more_open', [], 'allocation'));

            return $this->redirectToRoute('app_tools_referring_review', array_filter(['search' => $search]));
        }

        return $this->redirectToRoute('app_tools_referring_review_item', array_filter(['id' => $next, 'search' => $search]));
    }

    private function searchOf(Request $request): ?string
    {
        $search = trim($request->query->getString('search'));

        return '' === $search ? null : $search;
    }

    /**
     * @template TData
     *
     * @param FormInterface<TData> $form
     */
    private function isClicked(FormInterface $form, string $name): bool
    {
        $button = $form->get($name);

        return $button instanceof ClickableInterface && $button->isClicked();
    }
}
