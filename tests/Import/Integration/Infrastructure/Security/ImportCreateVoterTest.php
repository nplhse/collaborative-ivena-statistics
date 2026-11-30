<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Security;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Application\Service\ImportHospitalOverride;
use App\Import\Application\Service\ImportUploadTargets;
use App\Import\Infrastructure\Security\Voter\ImportCreateVoter;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ImportCreateVoterTest extends KernelTestCase
{
    use Factories;

    private ImportCreateVoter $voter;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->voter = self::getContainer()->get(ImportCreateVoter::class);
    }

    public function testGrantedWithoutSubjectForHospitalOwner(): void
    {
        $owner = $this->participant();
        HospitalFactory::createOne(['owner' => $owner]);

        $vote = $this->voter->vote($this->token($owner), null, [ImportCreateVoter::CREATE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDeniedWithoutSubjectForParticipantWithoutUploadRight(): void
    {
        $user = $this->participant();
        $this->foreignHospital();

        $vote = $this->voter->vote($this->token($user), null, [ImportCreateVoter::CREATE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testGrantedForTheOwnHospitalAsSubject(): void
    {
        $owner = $this->participant();
        $own = HospitalFactory::createOne(['owner' => $owner]);
        $this->foreignHospital();

        $vote = $this->voter->vote($this->token($owner), $own, [ImportCreateVoter::CREATE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDeniedForAForeignHospitalAsSubject(): void
    {
        $owner = $this->participant();
        HospitalFactory::createOne(['owner' => $owner]);
        $foreign = $this->foreignHospital();

        $vote = $this->voter->vote($this->token($owner), $foreign, [ImportCreateVoter::CREATE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDeniedForAnonymousUser(): void
    {
        $token = new NullToken();

        $vote = $this->voter->vote($token, null, [ImportCreateVoter::CREATE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testAbstainsOnOtherAttributes(): void
    {
        $owner = $this->participant();
        $hospital = HospitalFactory::createOne(['owner' => $owner]);

        $vote = $this->voter->vote($this->token($owner), $hospital, ['VIEW']);

        self::assertSame(Voter::ACCESS_ABSTAIN, $vote);
    }

    public function testAbstainsOnOtherSubjects(): void
    {
        $owner = $this->participant();
        HospitalFactory::createOne(['owner' => $owner]);

        $vote = $this->voter->vote($this->token($owner), $owner, [ImportCreateVoter::CREATE]);

        self::assertSame(Voter::ACCESS_ABSTAIN, $vote);
    }

    public function testHospitalOverrideOptionWithoutSubjectIsDeniedOutsideDevAndDemo(): void
    {
        // The test kernel runs in `test`, where the option does not exist even for the hospital owner.
        $owner = $this->participant();
        HospitalFactory::createOne(['owner' => $owner]);

        $vote = $this->voter->vote($this->token($owner), null, [ImportCreateVoter::OPTION_HOSPITAL_OVERRIDE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testHospitalOverrideOptionForTheOwnHospitalIsDeniedOutsideDevAndDemo(): void
    {
        $owner = $this->participant();
        $own = HospitalFactory::createOne(['owner' => $owner]);

        $vote = $this->voter->vote($this->token($owner), $own, [ImportCreateVoter::OPTION_HOSPITAL_OVERRIDE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testHospitalOverrideOptionWithoutSubjectIsGrantedToAnUploaderInDemo(): void
    {
        $owner = $this->participant();
        HospitalFactory::createOne(['owner' => $owner]);

        $vote = $this->demoVoter()->vote($this->token($owner), null, [ImportCreateVoter::OPTION_HOSPITAL_OVERRIDE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testHospitalOverrideOptionForTheOwnHospitalIsGrantedInDemo(): void
    {
        $owner = $this->participant();
        $own = HospitalFactory::createOne(['owner' => $owner]);

        $vote = $this->demoVoter()->vote($this->token($owner), $own, [ImportCreateVoter::OPTION_HOSPITAL_OVERRIDE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testHospitalOverrideOptionForAForeignHospitalIsDeniedInDemo(): void
    {
        $owner = $this->participant();
        HospitalFactory::createOne(['owner' => $owner]);
        $foreign = $this->foreignHospital();

        $vote = $this->demoVoter()->vote($this->token($owner), $foreign, [ImportCreateVoter::OPTION_HOSPITAL_OVERRIDE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testHospitalOverrideOptionIsDeniedToAUserWithoutUploadRightInDemo(): void
    {
        $outsider = $this->participant();
        $this->foreignHospital();

        $vote = $this->demoVoter()->vote($this->token($outsider), null, [ImportCreateVoter::OPTION_HOSPITAL_OVERRIDE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    private function demoVoter(): ImportCreateVoter
    {
        return new ImportCreateVoter(
            self::getContainer()->get(ImportUploadTargets::class),
            new ImportHospitalOverride('demo'),
        );
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    /**
     * Without an explicit owner the factory may pick the user under test.
     */
    private function foreignHospital(): Hospital
    {
        return HospitalFactory::createOne(['owner' => UserFactory::createOne(['roles' => ['ROLE_USER']])]);
    }

    private function token(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}
