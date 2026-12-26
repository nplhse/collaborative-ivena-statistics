<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Infrastructure\Security;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\DataRequestStatus;
use App\Research\Domain\Enum\RoundKind;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\Research\Infrastructure\Security\Voter\DataRequestVoter;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Who may do what on a data extract request (ADR 045), with the real role hierarchy and state machine and without the
 * database. CHECK, COMMENT, MANAGE_QUERIES and RELEASE follow the rules in DataRequestAccessTest.
 *
 * The request belongs to user 1. User 4 is excluded from it. Users 2, 4 and 5 are eligible in its voting round.
 */
final class DataRequestVoterTest extends KernelTestCase
{
    private const array APPLICANT = [1, [UserRole::PARTICIPANT]];
    private const array APPLICANT_ON_THE_BOARD = [1, [UserRole::PARTICIPANT, UserRole::BOARD_MEMBER]];
    private const array BOARD_MEMBER = [2, [UserRole::PARTICIPANT, UserRole::BOARD_MEMBER]];
    private const array NEW_BOARD_MEMBER = [3, [UserRole::PARTICIPANT, UserRole::BOARD_MEMBER]];
    private const array EXCLUDED_BOARD_MEMBER = [4, [UserRole::PARTICIPANT, UserRole::BOARD_MEMBER]];
    private const array FORMER_BOARD_MEMBER = [5, [UserRole::PARTICIPANT]];
    private const array ADMIN = [6, [UserRole::ADMIN]];
    private const array PARTICIPANT = [7, [UserRole::PARTICIPANT]];
    private const array USER_WITHOUT_ROLE = [8, []];

    /**
     * @return iterable<string, array{string, array{int, list<string>}, DataRequestStatus, bool}>
     */
    public static function decisions(): iterable
    {
        yield 'the applicant sees their draft' => [DataRequestVoter::VIEW, self::APPLICANT, DataRequestStatus::Draft, true];
        yield 'a participant does not see a draft' => [DataRequestVoter::VIEW, self::PARTICIPANT, DataRequestStatus::Draft, false];
        yield 'a participant sees a submitted request' => [DataRequestVoter::VIEW, self::PARTICIPANT, DataRequestStatus::Submitted, true];
        yield 'a user who is not a participant sees no request' => [DataRequestVoter::VIEW, self::USER_WITHOUT_ROLE, DataRequestStatus::Submitted, false];

        yield 'the applicant sees the internal details' => [DataRequestVoter::VIEW_INTERNAL, self::APPLICANT, DataRequestStatus::Draft, true];
        yield 'a Board member sees the internal details' => [DataRequestVoter::VIEW_INTERNAL, self::BOARD_MEMBER, DataRequestStatus::Submitted, true];
        yield 'an administrator sees the internal details' => [DataRequestVoter::VIEW_INTERNAL, self::ADMIN, DataRequestStatus::Submitted, true];
        yield 'an administrator does not see the internal details of a draft' => [DataRequestVoter::VIEW_INTERNAL, self::ADMIN, DataRequestStatus::Draft, false];
        yield 'a participant does not see the internal details' => [DataRequestVoter::VIEW_INTERNAL, self::PARTICIPANT, DataRequestStatus::Submitted, false];

        yield 'the applicant edits a draft' => [DataRequestVoter::EDIT, self::APPLICANT, DataRequestStatus::Draft, true];
        yield 'the applicant does not edit during the review' => [DataRequestVoter::EDIT, self::APPLICANT, DataRequestStatus::InReview, false];
        yield 'an administrator does not edit' => [DataRequestVoter::EDIT, self::ADMIN, DataRequestStatus::Draft, false];

        yield 'the applicant submits a draft' => [DataRequestVoter::SUBMIT, self::APPLICANT, DataRequestStatus::Draft, true];
        yield 'the applicant does not submit a returned request without a new version' => [DataRequestVoter::SUBMIT, self::APPLICANT, DataRequestStatus::Returned, false];
        yield 'an administrator does not submit' => [DataRequestVoter::SUBMIT, self::ADMIN, DataRequestStatus::Draft, false];

        yield 'the applicant withdraws' => [DataRequestVoter::WITHDRAW, self::APPLICANT, DataRequestStatus::InReview, true];
        yield 'the applicant does not withdraw a rejected request' => [DataRequestVoter::WITHDRAW, self::APPLICANT, DataRequestStatus::Rejected, false];
        yield 'an administrator does not withdraw' => [DataRequestVoter::WITHDRAW, self::ADMIN, DataRequestStatus::InReview, false];

        yield 'an eligible Board member votes' => [DataRequestVoter::VOTE, self::BOARD_MEMBER, DataRequestStatus::InReview, true];
        yield 'a Board member who joined after the round opened does not vote' => [DataRequestVoter::VOTE, self::NEW_BOARD_MEMBER, DataRequestStatus::InReview, false];
        yield 'an excluded Board member does not vote' => [DataRequestVoter::VOTE, self::EXCLUDED_BOARD_MEMBER, DataRequestStatus::InReview, false];
        yield 'an eligible member who left the Board does not vote' => [DataRequestVoter::VOTE, self::FORMER_BOARD_MEMBER, DataRequestStatus::InReview, false];

        yield 'a Board member sees single votes' => [DataRequestVoter::VIEW_VOTES, self::BOARD_MEMBER, DataRequestStatus::InReview, true];
        yield 'an administrator sees single votes' => [DataRequestVoter::VIEW_VOTES, self::ADMIN, DataRequestStatus::InReview, true];
        yield 'an applicant on the Board does not see single votes' => [DataRequestVoter::VIEW_VOTES, self::APPLICANT_ON_THE_BOARD, DataRequestStatus::InReview, false];
        yield 'an excluded Board member does not see single votes' => [DataRequestVoter::VIEW_VOTES, self::EXCLUDED_BOARD_MEMBER, DataRequestStatus::InReview, false];
        yield 'a participant does not see single votes' => [DataRequestVoter::VIEW_VOTES, self::PARTICIPANT, DataRequestStatus::InReview, false];

        yield 'a Board member declares a conflict of interest' => [DataRequestVoter::EXCLUDE_SELF, self::BOARD_MEMBER, DataRequestStatus::InReview, true];
        yield 'an applicant on the Board declares none' => [DataRequestVoter::EXCLUDE_SELF, self::APPLICANT_ON_THE_BOARD, DataRequestStatus::InReview, false];
        yield 'an excluded Board member declares none again' => [DataRequestVoter::EXCLUDE_SELF, self::EXCLUDED_BOARD_MEMBER, DataRequestStatus::InReview, false];
        yield 'a Board member declares none after the decision' => [DataRequestVoter::EXCLUDE_SELF, self::BOARD_MEMBER, DataRequestStatus::Approved, false];
        yield 'an administrator declares none for themselves' => [DataRequestVoter::EXCLUDE_SELF, self::ADMIN, DataRequestStatus::InReview, false];

        yield 'an administrator records an exclusion' => [DataRequestVoter::RECORD_EXCLUSION, self::ADMIN, DataRequestStatus::InReview, true];
        yield 'an administrator records none after the decision' => [DataRequestVoter::RECORD_EXCLUSION, self::ADMIN, DataRequestStatus::Approved, false];
        yield 'a Board member does not record an exclusion' => [DataRequestVoter::RECORD_EXCLUSION, self::BOARD_MEMBER, DataRequestStatus::InReview, false];

        yield 'an administrator resolves a veto' => [DataRequestVoter::RESOLVE, self::ADMIN, DataRequestStatus::Stalled, true];
        yield 'an administrator resolves nothing without a veto' => [DataRequestVoter::RESOLVE, self::ADMIN, DataRequestStatus::InReview, false];
        yield 'a Board member does not resolve a veto' => [DataRequestVoter::RESOLVE, self::BOARD_MEMBER, DataRequestStatus::Stalled, false];
    }

    /**
     * @param array{int, list<string>} $person
     */
    #[DataProvider('decisions')]
    public function testTheDecisionFollowsThePersonAndTheStatus(string $attribute, array $person, DataRequestStatus $status, bool $granted): void
    {
        $user = $this->user(...$person);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        $vote = self::getContainer()->get(DataRequestVoter::class)->vote($token, $this->request($status), [$attribute]);

        self::assertSame($granted ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED, $vote);
    }

    private function request(DataRequestStatus $status): DataRequest
    {
        $at = new \DateTimeImmutable('2026-12-01 09:00');
        $request = new DataRequest($this->user(...self::APPLICANT), $this->content(), $at);
        if (DataRequestStatus::Draft === $status) {
            return $request;
        }

        $request->recordSubmission($at);
        $request->exclude($this->user(...self::EXCLUDED_BOARD_MEMBER), 'Advises the applicant.', null, $at);
        $request->openRound(RoundKind::Initial, [self::BOARD_MEMBER[0], self::EXCLUDED_BOARD_MEMBER[0], self::FORMER_BOARD_MEMBER[0]], null, $at, $at->modify('+14 days'));
        $request->setMarking($status->value);

        return $request;
    }

    /**
     * @param list<string> $roles
     */
    private function user(int $id, array $roles): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);
        $user->setUsername('user-'.$id);
        $user->setRoles($roles);

        return $user;
    }

    private function content(): DataRequestContent
    {
        return new DataRequestContent(
            title: 'Title',
            summary: 'Summary',
            institution: 'University',
            enrichmentPlanned: false,
            purpose: 'Purpose',
            periodFrom: new \DateTimeImmutable('2024-01-01'),
            periodTo: new \DateTimeImmutable('2024-12-31'),
            population: 'All allocations',
            variables: 'Month',
            granularity: 'Month',
            recipients: 'Team',
            enrichmentDetails: null,
            singleCases: false,
            description: 'Description',
            dataNeeds: 'Data needs',
            responsiblePersons: 'Dr. A',
            conflictsOfInterest: 'none',
            ethics: 'Not needed',
        );
    }
}
