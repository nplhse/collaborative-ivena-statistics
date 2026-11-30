<?php

declare(strict_types=1);

namespace App\Feedback\UI\Http\Controller;

use App\Feedback\Application\Contract\FeedbackSpamHistoryLookupInterface;
use App\Feedback\Application\FeedbackMessageFingerprint;
use App\Feedback\Application\FeedbackSpamChecker;
use App\Feedback\Application\FeedbackSpamCheckResult;
use App\Feedback\Application\FeedbackSpamRejectLogger;
use App\Feedback\Application\RecordFeedbackHandler;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Feedback\UI\Form\FeedbackSubmitFormType;
use App\Feedback\UI\Http\FeedbackRedirectTargetResolver;
use App\Feedback\UI\Http\FeedbackSubmissionInput;
use App\Shared\Application\Privacy\KeyedHash;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;

final class FeedbackSubmitController extends AbstractController
{
    public function __construct(
        private readonly RecordFeedbackHandler $recordFeedbackHandler,
        private readonly FeedbackRedirectTargetResolver $redirectTargetResolver,
        private readonly FeedbackSpamChecker $feedbackSpamChecker,
        private readonly FeedbackSpamRejectLogger $feedbackSpamRejectLogger,
        private readonly ClockInterface $clock,
        private readonly FeedbackSpamHistoryLookupInterface $spamHistoryQuery,
        private readonly KeyedHash $keyedHash,
    ) {
    }

    #[Route('/feedback', name: 'app_feedback_submit', methods: ['POST'])]
    public function __invoke(
        Request $request,
        #[Autowire(service: 'limiter.feedback_submit')]
        RateLimiterFactory $feedbackSubmitLimiter,
        #[Autowire(service: 'limiter.feedback_submit_anonymous_ip')]
        RateLimiterFactory $anonymousIpLimiter,
        #[Autowire(service: 'limiter.feedback_submit_anonymous_email')]
        RateLimiterFactory $anonymousEmailLimiter,
        #[Autowire('%app.version%')]
        string $appVersion,
    ): RedirectResponse {
        $user = $this->getUser();

        $guestRequired = !$user instanceof User;
        $form = $this->createForm(FeedbackSubmitFormType::class, null, [
            'guest_email_required' => $guestRequired,
        ]);
        $form->handleRequest($request);

        $redirectRaw = $form->get('_redirect_target')->getData();
        $target = $this->redirectTargetResolver->resolve(\is_scalar($redirectRaw) ? (string) $redirectRaw : '/');

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('danger', new TranslatableMessage('feedback.flash.validation_error', domain: 'feedback'));

            return $this->redirect($target);
        }

        $userIdPart = '0';
        if ($user instanceof User) {
            $id = $user->getId();
            $userIdPart = null !== $id ? (string) $id : '0';
        }

        // Guests are limited per IP, signed-in users per account; the key holds no raw IP address (#1910, #1982).
        $limiterKey = $guestRequired
            ? 'feedback_ip_'.$this->keyedHash->ofIp($request->getClientIp())
            : 'feedback_user_'.$userIdPart;
        $limit = $feedbackSubmitLimiter->create($limiterKey)->consume(1);

        if (!$limit->isAccepted()) {
            if ($guestRequired) {
                $this->logSpamRejected($request, null, null, null, 'feedback_submit');

                return $this->successRedirect($target);
            }

            $this->addFlash('warning', new TranslatableMessage('feedback.flash.rate_limited', domain: 'feedback'));

            return $this->redirect($target);
        }

        /** @var array<string, mixed> $data */
        $data = $form->getData();
        $category = $data['category'] ?? null;
        if (!$category instanceof FeedbackCategory) {
            $this->addFlash('danger', new TranslatableMessage('feedback.flash.validation_error', domain: 'feedback'));

            return $this->redirect($target);
        }

        $message = isset($data['message']) && \is_string($data['message']) ? $data['message'] : '';

        $guestEmail = null;
        if ($guestRequired) {
            $ge = $data['guestEmail'] ?? null;
            $guestEmail = \is_string($ge) && '' !== trim($ge) ? trim($ge) : null;
        } elseif ($user instanceof User) {
            $guestEmail = null;
        }

        if ($guestRequired) {
            $anonymousIpKey = 'anon_ip_'.$this->keyedHash->ofIp($request->getClientIp());
            if (!$anonymousIpLimiter->create($anonymousIpKey)->consume(1)->isAccepted()) {
                $this->logSpamRejected($request, null, $guestEmail, null, 'anonymous_ip');

                return $this->successRedirect($target);
            }

            if (null !== $guestEmail) {
                $anonymousEmailKey = 'anon_email_'.$this->keyedHash->of('email', mb_strtolower($guestEmail));
                if (!$anonymousEmailLimiter->create($anonymousEmailKey)->consume(1)->isAccepted()) {
                    $this->logSpamRejected($request, null, $guestEmail, null, 'anonymous_email');

                    return $this->successRedirect($target);
                }
            }
        }

        $routeName = FeedbackSubmissionInput::routeName($form->get('_source_route')->getData());

        $spamDecision = $this->feedbackSpamChecker->check(
            $message,
            FeedbackSubmissionInput::honeypot($form->get('website')->getData(), $form->get('subject')->getData()),
            FeedbackSubmissionInput::renderedAt($form->get('renderedAt')->getData()),
            $this->clock->now()->getTimestamp(),
            $user instanceof User,
            null !== $routeName,
            $this->spamHistoryQuery->lookup($guestEmail, FeedbackMessageFingerprint::fromMessage($message)),
        );
        if ($spamDecision->isRejected()) {
            $this->logSpamRejected($request, $user instanceof User ? $user : null, $guestEmail, $spamDecision, '');

            return $this->successRedirect($target);
        }

        $context = FeedbackSubmissionInput::context(
            $form->get('_source_route_params')->getData(),
            $form->get('extraContext')->getData(),
        );

        $pageUrl = $request->getSchemeAndHttpHost().$target;

        $appVersionTrim = trim($appVersion);

        $this->recordFeedbackHandler->execute(
            $category,
            $message,
            $guestEmail,
            $user instanceof User ? $user : null,
            $pageUrl,
            $routeName,
            $context,
            $request->headers->get('User-Agent'),
            '' !== $appVersionTrim ? $appVersionTrim : null,
            $spamDecision,
        );

        return $this->successRedirect($target);
    }

    private function successRedirect(string $target): RedirectResponse
    {
        $this->addFlash('success', new TranslatableMessage('feedback.flash.success', domain: 'feedback'));

        return $this->redirect($target);
    }

    private function logSpamRejected(
        Request $request,
        ?User $user,
        ?string $guestEmail,
        ?FeedbackSpamCheckResult $spamDecision,
        string $rateLimiterHit,
    ): void {
        $this->feedbackSpamRejectLogger->logRejected(
            $user,
            $guestEmail,
            $request->getClientIp(),
            $spamDecision,
            $rateLimiterHit,
        );
    }
}
