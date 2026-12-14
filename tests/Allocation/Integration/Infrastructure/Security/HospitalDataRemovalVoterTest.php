<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Security;

use App\Allocation\Application\Security\HospitalDataRemovalAttribute;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\Allocation\Infrastructure\Security\Voter\HospitalDataRemovalVoter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Without a signed-in user nobody removes hospital data or follows a removal (#1539); other attributes are not the
 * voter's business. The rules for signed-in users are covered by HospitalDataRemovalControllerTest.
 */
final class HospitalDataRemovalVoterTest extends KernelTestCase
{
    public function testAnonymousVisitorsAreDeniedAndOtherAttributesAbstain(): void
    {
        $voter = self::getContainer()->get(HospitalDataRemovalVoter::class);
        self::assertInstanceOf(HospitalDataRemovalVoter::class, $voter);
        $token = new NullToken();
        $hospital = new Hospital();
        $run = new HospitalDataRemovalRun($hospital, null, ['allocation'], new \DateTimeImmutable('2026-12-10 10:00'));

        self::assertSame(
            [VoterInterface::ACCESS_DENIED, VoterInterface::ACCESS_DENIED, VoterInterface::ACCESS_ABSTAIN, VoterInterface::ACCESS_ABSTAIN],
            [
                $voter->vote($token, $hospital, [HospitalDataRemovalAttribute::REMOVE]),
                $voter->vote($token, $run, [HospitalDataRemovalAttribute::VIEW_RUN]),
                $voter->vote($token, $run, [HospitalDataRemovalAttribute::REMOVE]),
                $voter->vote($token, $hospital, ['EDIT']),
            ],
        );
    }
}
