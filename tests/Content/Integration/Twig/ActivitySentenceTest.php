<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Twig;

use App\User\Application\Explore\ProfileActivityType;
use App\User\Application\Explore\ProjectActivity;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

/**
 * An activity reads as one sentence: who did what with what (`@Content/dashboard/_activity_items.html.twig`). Which
 * lists include the entries is covered by the functional tests of those pages.
 */
final class ActivitySentenceTest extends KernelTestCase
{
    private const string HOSPITAL = '2ff031a9-3e94-5ece-8ecd-43ca1881d81f';

    /**
     * @param array<string, string|int> $object
     */
    #[DataProvider('sentences')]
    public function testActivityReadsAsASentence(ProfileActivityType $type, array $object, string $expected): void
    {
        $this->signInAsParticipant();
        $activity = $this->activity($type, $object);

        $sentence = $this->sentence($activity);

        // AA: the initials of the inline avatar in front of the name.
        self::assertSame('AA '.$expected, trim((string) preg_replace('/\s+/u', ' ', $sentence->text())));
    }

    /**
     * @return iterable<string, array{ProfileActivityType, array<string, string|int>, string}>
     */
    public static function sentences(): iterable
    {
        $hospital = ['hospitalName' => 'Klinik A', 'hospitalPublicId' => self::HOSPITAL];

        yield 'joined' => [ProfileActivityType::JOINED, [], 'Ada Admin joined the platform.'];
        yield 'first import' => [ProfileActivityType::FIRST_IMPORT, ['milestone' => 1, ...$hospital], 'Ada Admin imported data for Klinik A for the first time.'];
        yield 'milestone' => [ProfileActivityType::IMPORT_MILESTONE, ['milestone' => 10, ...$hospital], 'Ada Admin has completed 10 data imports in total, most recently for Klinik A.'];
        yield 'milestone without hospital' => [ProfileActivityType::IMPORT_MILESTONE, ['milestone' => 10], 'Ada Admin has completed 10 data imports in total.'];
        yield 'post' => [ProfileActivityType::POST_PUBLISHED, ['postTitle' => 'Launch'], 'Ada Admin published the post “Launch”.'];
        yield 'comment' => [ProfileActivityType::COMMENT_CREATED, ['postTitle' => 'Launch'], 'Ada Admin commented on “Launch”.'];
        yield 'comment without post' => [ProfileActivityType::COMMENT_CREATED, [], 'Ada Admin commented on a post.'];
        yield 'associated' => [ProfileActivityType::HOSPITAL_ASSOCIATED, $hospital, 'Ada Admin is now associated with Klinik A.'];
        yield 'disassociated' => [ProfileActivityType::HOSPITAL_DISASSOCIATED, $hospital, 'Ada Admin is no longer associated with Klinik A.'];
        yield 'owner granted' => [ProfileActivityType::HOSPITAL_OWNER_GRANTED, $hospital, 'Ada Admin is now responsible for Klinik A.'];
        yield 'owner revoked' => [ProfileActivityType::HOSPITAL_OWNER_REVOKED, $hospital, 'Ada Admin is no longer responsible for Klinik A.'];
    }

    public function testAParticipantGetsLinksToTheActorThePostAndTheHospital(): void
    {
        $this->signInAsParticipant();

        $post = $this->sentence($this->activity(ProfileActivityType::POST_PUBLISHED, ['postTitle' => 'Launch', 'postSlug' => 'launch']));
        $hospital = $this->sentence($this->activity(ProfileActivityType::HOSPITAL_ASSOCIATED, ['hospitalName' => 'Klinik A', 'hospitalPublicId' => self::HOSPITAL]));

        self::assertSame(['/explore/user/ada', '/blog/launch'], $post->filter('a')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
        self::assertSame(['/explore/user/ada', '/explore/hospital/'.self::HOSPITAL], $hospital->filter('a')->each(static fn (Crawler $link): string => (string) $link->attr('href')));
    }

    public function testNamesAndTitlesAreEscapedInTheSentence(): void
    {
        $this->signInAsParticipant();
        $activity = $this->activity(ProfileActivityType::POST_PUBLISHED, ['postTitle' => '<img src=x onerror=alert(1)>'], '<b>Ada</b>');

        $sentence = $this->sentence($activity);

        self::assertCount(0, $sentence->filter('img'));
        self::assertCount(0, $sentence->filter('b'));
        self::assertStringContainsString('<img src=x onerror=alert(1)>', $sentence->text());
        self::assertStringContainsString('<b>Ada</b>', $sentence->text());
    }

    /**
     * @param array<string, string|int> $object
     */
    private function activity(ProfileActivityType $type, array $object, string $displayName = 'Ada Admin'): ProjectActivity
    {
        return new ProjectActivity(
            occurredAt: new \DateTimeImmutable('2026-01-01 10:00:00'),
            type: $type,
            stableId: 'sentence-'.$type->value,
            actorUsername: 'ada',
            hospitalName: isset($object['hospitalName']) ? (string) $object['hospitalName'] : null,
            hospitalPublicId: isset($object['hospitalPublicId']) ? (string) $object['hospitalPublicId'] : null,
            milestone: isset($object['milestone']) ? (int) $object['milestone'] : null,
            postTitle: isset($object['postTitle']) ? (string) $object['postTitle'] : null,
            postSlug: isset($object['postSlug']) ? (string) $object['postSlug'] : null,
            actorId: 7,
            actorDisplayName: $displayName,
        );
    }

    private function sentence(ProjectActivity $activity): Crawler
    {
        $html = self::getContainer()->get(Environment::class)->render('@Content/dashboard/_activity_items.html.twig', ['activities' => [$activity]]);
        $sentence = new Crawler($html)->filter('[data-testid="activity-sentence"]');
        self::assertCount(1, $sentence);

        return $sentence;
    }

    private function signInAsParticipant(): void
    {
        $user = new User();
        $user->setUsername('viewer');
        $user->setRoles(['ROLE_USER', 'ROLE_PARTICIPANT']);

        /** @var TokenStorageInterface $tokenStorage */
        $tokenStorage = self::getContainer()->get('security.token_storage');
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
