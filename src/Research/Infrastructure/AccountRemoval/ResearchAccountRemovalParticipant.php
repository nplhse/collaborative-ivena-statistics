<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\AccountRemoval;

use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface;
use App\Shared\Application\AccountRemoval\RemovedAccount;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Research part of the account removal (ADR 052): the account's open data extract requests are withdrawn. A release
 * always goes to the applicant of its request (`DataRequest::release()`), so the withdrawal also ends the releases to
 * the account and cancels their exports. Votes, comments, events and finished requests stay with the account as their
 * pseudonymous reference.
 *
 * Runs last, because a withdrawal removes export archives right away; the files cannot come back if a later step
 * failed and the removal rolled back.
 *
 * @psalm-suppress UnusedClass Tagged via AccountRemovalParticipantInterface.
 */
#[AsTaggedItem(priority: -100)]
final readonly class ResearchAccountRemovalParticipant implements AccountRemovalParticipantInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DataRequestRepository $requests,
        private DataRequestService $requestService,
        #[Target('data_request.state_machine')]
        private WorkflowInterface $stateMachine,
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
            if ($this->stateMachine->can($request, 'withdraw')) {
                $this->requestService->withdraw($user, $request);
                ++$withdrawn;
            }
        }

        return ['withdrawn_requests' => $withdrawn];
    }
}
