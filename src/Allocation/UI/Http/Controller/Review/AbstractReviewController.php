<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Review;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What the decision pages of the review tools share.
 */
abstract class AbstractReviewController extends AbstractController
{
    /**
     * @template TData
     *
     * @param FormInterface<TData> $form
     */
    protected function isClicked(FormInterface $form, string $name): bool
    {
        $button = $form->get($name);

        return $button instanceof ClickableInterface && $button->isClicked();
    }

    protected function searchOf(Request $request): ?string
    {
        $search = trim($request->query->getString('search'));

        return '' === $search ? null : $search;
    }

    /**
     * Opens the next open entry, or the worklist with a message when nothing is open.
     */
    protected function redirectToOpenItem(?int $nextId, ?string $search, string $itemRoute, string $worklistRoute, string $nothingOpenMessage): RedirectResponse
    {
        if (null === $nextId) {
            $this->addFlash('info', new TranslatableMessage($nothingOpenMessage, domain: 'allocation'));

            return $this->redirectToRoute($worklistRoute, array_filter(['search' => $search]));
        }

        return $this->redirectToRoute($itemRoute, array_filter(['id' => $nextId, 'search' => $search]));
    }
}
