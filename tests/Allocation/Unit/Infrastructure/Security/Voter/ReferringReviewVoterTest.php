<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\Security\Voter;

use App\Allocation\Application\Contracts\OwnedHospitalsReaderInterface;
use App\Allocation\Application\Contracts\ReferringReviewReaderInterface;
use App\Allocation\Application\Security\ReferringReviewAttribute;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\Allocation\Infrastructure\Security\Voter\ReferringReviewVoter;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

/**
 * Who may see the referring review and decide or correct a term (ADR 054, section 7). User 7 owns hospital 3; open term
 * 11 occurs in hospital 3, open term 12 only elsewhere.
 */
final class ReferringReviewVoterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function cases(): iterable
    {
        yield 'admin sees the tool' => ['admin', 'view', VoterInterface::ACCESS_GRANTED];
        yield 'owner sees the tool' => ['owner', 'view', VoterInterface::ACCESS_GRANTED];
        yield 'user without hospital does not' => ['user', 'view', VoterInterface::ACCESS_DENIED];
        yield 'owner decides an open term of an own hospital' => ['owner', 'decide-own', VoterInterface::ACCESS_GRANTED];
        yield 'owner does not decide an open term of other hospitals' => ['owner', 'decide-other', VoterInterface::ACCESS_DENIED];
        yield 'admin decides any open term' => ['admin', 'decide-other', VoterInterface::ACCESS_GRANTED];
        yield 'nobody decides a decided term' => ['admin', 'decide-decided', VoterInterface::ACCESS_DENIED];
        yield 'admin corrects a decided term' => ['admin', 'correct-decided', VoterInterface::ACCESS_GRANTED];
        yield 'owner does not correct' => ['owner', 'correct-decided', VoterInterface::ACCESS_DENIED];
    }

    #[DataProvider('cases')]
    public function testVote(string $who, string $what, int $expected): void
    {
        $reader = $this->createStub(ReferringReviewReaderInterface::class);
        $ownedHospitals = $this->createStub(OwnedHospitalsReaderInterface::class);
        $ownedHospitals->method('ownedHospitalIds')->willReturnCallback(static fn (int $userId): array => 7 === $userId ? [3] : []);
        $reader->method('hasLinksInHospitals')->willReturnCallback(static fn (int $termId, array $hospitalIds): bool => 11 === $termId && \in_array(3, $hospitalIds, true));
        $voter = new ReferringReviewVoter(new RoleHierarchy([UserRole::ADMIN => [UserRole::USER]]), $reader, $ownedHospitals);

        [$attribute, $subject] = match ($what) {
            'view' => [ReferringReviewAttribute::VIEW, null],
            'decide-own' => [ReferringReviewAttribute::DECIDE, $this->term(11)],
            'decide-other' => [ReferringReviewAttribute::DECIDE, $this->term(12)],
            'decide-decided' => [ReferringReviewAttribute::DECIDE, $this->term(11, true)],
            default => [ReferringReviewAttribute::CORRECT, $this->term(11, true)],
        };

        self::assertSame($expected, $voter->vote($this->token($who), $subject, [$attribute]));
    }

    public function testAnonymousTokenIsDenied(): void
    {
        $voter = new ReferringReviewVoter(new RoleHierarchy([]), $this->createStub(ReferringReviewReaderInterface::class), $this->createStub(OwnedHospitalsReaderInterface::class));
        $user = new User();

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new UsernamePasswordToken($user, 'main', []), null, [ReferringReviewAttribute::VIEW]));
    }

    private function term(int $id, bool $decided = false): ReferringTerm
    {
        $term = new ReferringTerm('musterstadt', new \DateTimeImmutable('2026-12-16 10:00:00'));
        new \ReflectionProperty(ReferringTerm::class, 'id')->setValue($term, $id);
        if ($decided) {
            $term->assignHospital(new Hospital());
        }

        return $term;
    }

    private function token(string $who): UsernamePasswordToken
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, match ($who) {
            'owner' => 7,
            'admin' => 1,
            default => 9,
        });
        if ('owner' === $who) {
            $user->addHospital(new Hospital());
        }

        return new UsernamePasswordToken($user, 'main', 'admin' === $who ? [UserRole::ADMIN] : [UserRole::USER]);
    }
}
