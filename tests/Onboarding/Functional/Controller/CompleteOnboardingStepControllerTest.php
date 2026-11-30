<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Infrastructure\Repository\UserOnboardingStepRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Access rules of the endpoint. Which step can be marked and that marking twice stores one entry is covered by
 * OnboardingProgressServiceTest and OnboardingStepRulesTest.
 */
#[ResetDatabase]
final class CompleteOnboardingStepControllerTest extends WebTestCase
{
    use Factories;

    public function testParticipantCanMarkAvailableStepComplete(): void
    {
        $client = self::createClient();
        $user = $this->participantOwningAHospital();
        $client->loginUser($user);

        $this->complete($client, OnboardingStepKey::VerifyOwnClinic);

        self::assertResponseRedirects('/');
        self::assertNotNull(self::getContainer()->get(UserOnboardingStepRepository::class)->findForUserAndStep($user, OnboardingStepKey::VerifyOwnClinic));
    }

    /** @return iterable<string, array{string, string}> */
    public static function referers(): iterable
    {
        yield 'path on this site' => ['http://localhost/explore', 'http://localhost/explore'];
        yield 'foreign site' => ['https://evil.example/phish', '/'];
        yield 'protocol-relative foreign site' => ['//evil.example/phish', '/'];
    }

    /** #1913: back to the page the step was marked on, but never to another site. */
    #[DataProvider('referers')]
    public function testRedirectsBackOnlyWithinTheSite(string $referer, string $expectedTarget): void
    {
        $client = self::createClient();
        $client->loginUser($this->participantOwningAHospital());

        $this->complete($client, OnboardingStepKey::VerifyOwnClinic, $referer);

        self::assertResponseRedirects($expectedTarget);
    }

    public function testRequestStepCannotBeMarkedComplete(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $client->loginUser($user);

        $this->complete($client, OnboardingStepKey::RequestClinicAccess);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(self::getContainer()->get(UserOnboardingStepRepository::class)->findForUserAndStep($user, OnboardingStepKey::RequestClinicAccess));
    }

    public function testCannotMarkStepThreeBeforeStepTwo(): void
    {
        $client = self::createClient();
        $client->loginUser($this->participantOwningAHospital());

        $this->complete($client, OnboardingStepKey::StartFirstImport);

        self::assertResponseStatusCodeSame(403);
    }

    public function testInvalidCsrfIsRejected(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_POST, '/onboarding/steps/view_explore_data/complete', [
            '_token' => 'invalid',
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testUnknownStepReturnsNotFound(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        $client->request(Request::METHOD_POST, '/onboarding/steps/unknown_step/complete', [
            '_token' => 'invalid',
        ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testCompleteIsForbiddenWithoutParticipantRole(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER']]));

        $client->request(Request::METHOD_POST, '/onboarding/steps/request_clinic_access/complete', [
            '_token' => 'unused',
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    private function participantOwningAHospital(): User
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $state = StateFactory::createOne(['createdBy' => $user]);
        HospitalFactory::createOne([
            'createdBy' => $user,
            'dispatchArea' => DispatchAreaFactory::createOne(['createdBy' => $user, 'state' => $state]),
            'owner' => $user,
            'state' => $state,
        ]);

        return $user;
    }

    private function complete(KernelBrowser $client, OnboardingStepKey $step, ?string $referer = null): void
    {
        $client->request(Request::METHOD_POST, \sprintf('/onboarding/steps/%s/complete', $step->value), [
            '_token' => $this->csrfToken($client, 'onboarding_complete_'.$step->value),
        ], server: null !== $referer ? ['HTTP_REFERER' => $referer] : []);
    }

    /**
     * Stores the token in the session that loginUser() opened, as the dashboard does when it renders the step, so the
     * test needs no page request.
     */
    private function csrfToken(KernelBrowser $client, string $tokenId): string
    {
        $container = $client->getContainer();
        $session = $container->get('session.factory')->createSession();
        $session->setId((string) $client->getCookieJar()->get($session->getName())?->getValue());
        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        try {
            $token = (string) $container->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
            $session->save();
        } finally {
            $container->get('request_stack')->pop();
        }

        return $token;
    }
}
