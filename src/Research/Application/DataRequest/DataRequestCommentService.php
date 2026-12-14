<?php

declare(strict_types=1);

namespace App\Research\Application\DataRequest;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestComment;
use App\Research\Domain\Enum\Visibility;
use App\Research\Domain\Exception\DataRequestException;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Comments on a data extract request's timeline (ADR 045). Who reads and writes which level, DataRequestAccess decides.
 *
 * A reply never reaches more readers than the comment it answers; a broader choice is narrowed to the parent's level.
 * The visibility is fixed once a comment is posted; comments are not edited.
 */
final readonly class DataRequestCommentService
{
    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DataRequestChangeAnnouncer $changes,
        private AuditContext $auditContext,
        private ClockInterface $clock,
        private DataRequestAccess $access,
    ) {
    }

    /** @return list<Visibility> */
    public function readableLevels(User $user, DataRequest $request): array
    {
        return $this->access->readableLevels($user, $request);
    }

    /** @return list<Visibility> */
    public function writableLevels(User $user, DataRequest $request): array
    {
        return $this->access->writableLevels($user, $request);
    }

    public function canComment(User $user, DataRequest $request): bool
    {
        return $this->access->canComment($user, $request);
    }

    /**
     * @throws DataRequestRefused
     */
    public function post(User $author, DataRequest $request, string $body, Visibility $visibility, ?int $parentId): void
    {
        if (!\in_array($visibility, $this->writableLevels($author, $request), true)) {
            throw new DataRequestRefused(DataRequestRefused::NOT_ALLOWED);
        }

        $parent = null;
        if (null !== $parentId) {
            $parent = $request->findComment($parentId);
            if (!$parent instanceof DataRequestComment || !\in_array($parent->getVisibility(), $this->readableLevels($author, $request), true)) {
                throw new DataRequestRefused(DataRequestRefused::NOT_ALLOWED);
            }

            if ($parent->getVisibility()->isNarrowerThan($visibility)) {
                $visibility = $parent->getVisibility();
            }
        }

        try {
            $request->addComment($author, $body, $visibility, $parent, $this->clock->now());
        } catch (DataRequestException $exception) {
            throw new DataRequestRefused(DataRequestRefused::COMMENT_INVALID, $exception);
        }

        $pending = $this->changes->pending($request);
        $this->auditContext->beginIntent('research.data_request.commented', ['data_request_id' => $request->getId(), 'visibility' => $visibility->value]);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }

        $this->changes->announce($request, $pending);
    }
}
