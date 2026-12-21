<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller\User;

use App\User\Domain\Entity\LoginFailureDaily;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\LoginFailureKind;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Security\LoginFailure\LoginFailureRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Wiring of the sign-in security page (#1487) and its incidents (#2861). Counts, grouping and the trend are tested on
 * the query and presenter level.
 */
#[ResetDatabase]
final class SignInSecurityControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    public function testAnAdministratorLiftsALockFromThePage(): void
    {
        self::mockTime('2026-11-29 10:00:00');
        $client = self::createClient();
        $locked = UserFactory::new(['username' => 'locked'])
            ->afterInstantiate(static fn (User $user) => $user->lockLoginUntil(new \DateTimeImmutable('2026-11-29 13:00:00')))
            ->create();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'admin']));
        $crawler = $client->request(Request::METHOD_GET, '/admin/operations/sign-in-security');
        $form = $crawler->filter('[data-testid="locked-accounts"]')->selectButton('Lift lock')->form();

        $client->submit($form);

        self::assertResponseRedirects();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $locked->getId())?->getLoginLockedUntil());
    }

    public function testAnAdministratorOpensAnIncidentFromTheListAndSeesTheAffectedAccount(): void
    {
        self::mockTime('2026-11-29 08:00:00');
        $client = self::createClient();
        UserFactory::createOne(['username' => 'target']);
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'admin']));
        $this->recordFailures('target', 1);
        self::mockTime('2026-11-29 10:00:00');
        $this->recordFailures('target', 5);

        $crawler = $client->request(Request::METHOD_GET, '/admin/operations/sign-in-security');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="incidents"] [data-incident]'));
        self::assertSelectorTextSame('[data-testid="small-incidents"]', '1 smaller incident is not listed.');

        $client->click($crawler->filter('[data-incident] .action-detail')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="affected-accounts"] tbody', 'target');
    }

    public function testThePeriodSwitchShowsOlderDays(): void
    {
        self::mockTime('2026-11-29 10:00:00');
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'admin']));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new LoginFailureDaily(new \DateTimeImmutable('2026-10-01'), 7, 0, 0, 0, 1, 1, 1, 1));
        $entityManager->flush();

        $client->request(Request::METHOD_GET, '/admin/operations/sign-in-security');
        self::assertSelectorNotExists('[data-testid="daily-failures"] tbody tr');

        $client->clickLink('90 days');

        self::assertSelectorCount(1, '[data-testid="daily-failures"] tbody tr');
    }

    public function testASmallIncidentHasNoDetailPage(): void
    {
        self::mockTime('2026-11-29 10:00:00');
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'admin']));
        $this->recordFailures('admin', 1);
        $id = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM login_failure_event');
        self::assertIsInt($id);

        $client->request(Request::METHOD_GET, '/admin/operations/sign-in-security/incidents/'.$id);

        self::assertResponseStatusCodeSame(404);
    }

    public function testParticipantsCannotOpenThePage(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asParticipant()->create(['username' => 'participant']));

        $client->request(Request::METHOD_GET, '/admin/operations/sign-in-security');

        self::assertResponseStatusCodeSame(403);
    }

    private function recordFailures(string $username, int $count): void
    {
        $recorder = self::getContainer()->get(LoginFailureRecorder::class);
        for ($i = 0; $i < $count; ++$i) {
            $recorder->record(LoginFailureKind::Failure, $username, '192.0.2.1');
        }
    }
}
