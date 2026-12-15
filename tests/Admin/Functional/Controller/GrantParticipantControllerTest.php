<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Admin\Application\Service\GrantParticipantUrlGenerator;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mime\Email;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The signed link that grants the participant role. How the link is built is tested in GrantParticipantUrlGeneratorTest;
 * the way from the admin mail to the welcome mail is the story MakeParticipantStoryTest.
 */
#[ResetDatabase]
final class GrantParticipantControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use MailerAssertionsTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::mockTime('2026-11-29 10:00:00 UTC');
        $this->client = self::createClient();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'grant-admin']));
    }

    public function testGrantParticipantIsIdempotent(): void
    {
        $target = UserFactory::createOne(['username' => 'grant-target', 'roles' => [UserRole::USER, UserRole::PARTICIPANT]]);

        $this->client->request(Request::METHOD_GET, $this->signedUrl($target));

        self::assertResponseRedirects();
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertContains(UserRole::PARTICIPANT, $target->getRoles());
        self::assertCount(0, $this->welcomeEmails());
    }

    public function testInvalidSignedUrlIsRejected(): void
    {
        $target = UserFactory::createOne(['username' => 'grant-target']);

        $this->client->request(Request::METHOD_GET, '/admin/users/'.$target->getId().'/grant-participant');

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheLinkIsStillAcceptedOneSecondBeforeItExpires(): void
    {
        $target = UserFactory::createOne(['username' => 'grant-target', 'roles' => [UserRole::USER]]);
        $url = $this->signedUrl($target);
        self::mockTime('2026-12-06 09:59:59 UTC');

        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseRedirects();
    }

    public function testExpiredSignedUrlIsRejected(): void
    {
        $target = UserFactory::createOne(['username' => 'grant-target', 'roles' => [UserRole::USER]]);
        $url = $this->signedUrl($target);
        self::mockTime('2026-12-06 10:00:00 UTC');

        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(403);
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertNotContains(UserRole::PARTICIPANT, $target->getRoles());
    }

    public function testALinkSignedWithoutExpirationIsRejected(): void
    {
        $target = UserFactory::createOne(['username' => 'grant-target', 'roles' => [UserRole::USER]]);
        // Valid signature, but no `_expiration` parameter, like the links sent before the Symfony 8.2 upgrade. Signing
        // with another expiration parameter name keeps the URL free of `_expiration` without the 8.2 deprecation.
        $secret = self::getContainer()->getParameter('kernel.secret');
        \assert(\is_string($secret));
        $url = new UriSigner($secret, '_hash', 'expires')->sign(
            'http://localhost/admin/users/'.$target->getId().'/grant-participant',
            new \DateTimeImmutable('2026-12-06 10:00:00 UTC'),
        );

        $this->client->request(Request::METHOD_GET, $url);

        self::assertResponseStatusCodeSame(403);
        \Zenstruck\Foundry\Persistence\refresh($target);
        self::assertNotContains(UserRole::PARTICIPANT, $target->getRoles());
    }

    private function signedUrl(User $target): string
    {
        return self::getContainer()->get(GrantParticipantUrlGenerator::class)->generate((int) $target->getId());
    }

    /**
     * @return list<Email>
     */
    private function welcomeEmails(): array
    {
        return array_values(array_filter(
            self::getMailerMessages(),
            static fn (object $message): bool => $message instanceof Email
                && 1 === preg_match('/Welcome to|Willkommen bei/', (string) $message->getSubject()),
        ));
    }
}
