<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\AccountRemoval;

use App\Research\Application\DataRequest\DataRequestReleaseService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Application\DataRequest\DataRequestWorkflow;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Shared\Application\AccountRemoval\AccountRemovalAfterCommitInterface;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Research part of the account removal (ADR 052): the account's open data extract requests are withdrawn. A release
 * always goes to the applicant of its request (`DataRequest::release()`), so the withdrawal also ends the releases to
 * the account and cancels their exports. Votes, comments, events and finished requests stay with the account as their
 * pseudonymous reference.
 *
 * The export archives of the withdrawn requests are removed only after the removal has committed (#2504), so a
 * rollback leaves them in place.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
#[AsTaggedItem(priority: -100)]
final class ResearchAccountRemovalParticipant implements AccountRemovalParticipantInterface, AccountRemovalAfterCommitInterface, ResetInterface
{
    /** @var list<string> archives of the withdrawn requests, removed after the commit */
    private array $archives = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataRequestRepository $requests,
        private readonly DataRequestService $requestService,
        private readonly DataRequestReleaseService $releases,
        #[Target('data_request.state_machine')]
        private readonly WorkflowInterface $stateMachine,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'research';
    }

    #[\Override]
    public function removeForAccount(RemovedAccount $account): array
    {
        $user = $this->entityManager->find(User::class, $account->id);
        if (!$user instanceof User) {
            return ['withdrawn_requests' => 0];
        }

        $withdrawn = 0;
        foreach ($this->requests->findForRequester($user) as $request) {
            if ($this->stateMachine->can($request, DataRequestWorkflow::WITHDRAW)) {
                $this->archives = [...$this->archives, ...$this->requestService->withdrawKeepingArchives($user, $request)];
                ++$withdrawn;
            }
        }

        return ['withdrawn_requests' => $withdrawn];
    }

    #[\Override]
    public function afterCommit(): void
    {
        $archives = $this->archives;
        $this->archives = [];
        try {
            $this->releases->removeArchives($archives);
        } catch (\Throwable $exception) {
            // The daily export clean-up removes archives that no run refers to any more.
            $this->logger->error('account_removal.research.archive_removal_failed', ['exception' => $exception, 'archives' => \count($archives)]);
        }
    }

    #[\Override]
    public function discard(): void
    {
        $this->archives = [];
    }

    #[\Override]
    public function reset(): void
    {
        $this->archives = [];
    }
}
