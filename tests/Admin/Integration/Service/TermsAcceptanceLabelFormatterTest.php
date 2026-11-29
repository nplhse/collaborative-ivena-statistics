<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Service;

use App\Admin\Application\Service\TermsAcceptanceLabelFormatter;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Application\Terms\TermsVersion;
use App\User\Domain\Entity\TermsAcceptance;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\TermsAcceptanceKind;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Repository\TermsAcceptanceRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Admin labels of the terms acceptance (#1564) and the upload authority (#1565). The pages that show them are tested
 * in TermsAcceptanceAdminDetailTest.
 */
#[ResetDatabase]
final class TermsAcceptanceLabelFormatterTest extends KernelTestCase
{
    use Factories;

    private const string NOT_CURRENT = ' <span class="badge badge-warning">not the current version</span>';

    /**
     * @param list<array{?string, string}> $acceptances version and time of each stored acceptance
     */
    #[DataProvider('userLabels')]
    public function testTheUserLabelNamesTheLatestAcceptance(?string $currentVersion, array $acceptances, string $expected): void
    {
        $user = UserFactory::createOne(['username' => 'terms-user']);
        foreach ($acceptances as [$version, $acceptedAt]) {
            $this->accept($user, TermsAcceptanceKind::Terms, $version, $acceptedAt);
        }

        self::assertSame($expected, $this->formatter($currentVersion)->forUser($user));
    }

    /**
     * @return iterable<string, array{?string, list<array{?string, string}>, string}>
     */
    public static function userLabels(): iterable
    {
        yield 'nothing accepted' => ['2026-12', [], 'No acceptance stored'];
        yield 'current version' => ['2026-12', [['2026-12', '2026-12-02 08:00']], 'Version 2026-12 on 02.12.2026 08:00'];
        yield 'older version' => ['2026-12', [['2026-06', '2026-06-10 09:30']], 'Version 2026-06 on 10.06.2026 09:30'.self::NOT_CURRENT];
        yield 'older version while no version is configured' => [null, [['2026-06', '2026-06-10 09:30']], 'Version 2026-06 on 10.06.2026 09:30'];
        yield 'accepted before versions existed' => ['2026-12', [[null, '2026-01-05 07:15']], 'Without version on 05.01.2026 07:15'.self::NOT_CURRENT];
        yield 'the latest of several acceptances' => ['2026-12', [['2026-06', '2026-06-10 09:30'], ['2026-12', '2026-12-02 08:00']], 'Version 2026-12 on 02.12.2026 08:00'];
    }

    public function testTheUploadAuthorityIsMissingWithoutAConfirmationForThisHospital(): void
    {
        $user = UserFactory::createOne(['username' => 'importer']);
        $hospital = HospitalFactory::createOne(['name' => 'Klinikum Nord']);
        $this->accept($user, TermsAcceptanceKind::UploadAuthority, '2026-12', '2026-12-03 11:00', HospitalFactory::createOne(['name' => 'Klinikum Süd']));

        self::assertSame(
            'Upload authority: <span class="badge badge-warning">not confirmed</span>',
            $this->formatter('2026-12')->uploadAuthorityFor($user, $hospital),
        );
    }

    public function testTheUploadAuthorityNamesTheConfirmationForThisHospital(): void
    {
        $user = UserFactory::createOne(['username' => 'importer']);
        $hospital = HospitalFactory::createOne(['name' => 'Klinikum Nord']);
        $this->accept($user, TermsAcceptanceKind::UploadAuthority, '2026-12', '2026-12-03 11:00', $hospital);

        self::assertSame(
            'Upload authority: Version 2026-12 on 03.12.2026 11:00',
            $this->formatter('2026-12')->uploadAuthorityFor($user, $hospital),
        );
    }

    public function testTheSummaryCountsWhoAcceptedTheCurrentVersion(): void
    {
        $current = UserFactory::createOne(['username' => 'current']);
        $older = UserFactory::createOne(['username' => 'older']);
        $never = UserFactory::createOne(['username' => 'never']);
        $this->accept($current, TermsAcceptanceKind::Terms, '2026-12', '2026-12-02 08:00');
        $this->accept($older, TermsAcceptanceKind::Terms, '2026-06', '2026-06-10 09:30');

        self::assertSame(
            'Accepted the current version 2026-12: 1 of 3',
            $this->formatter('2026-12')->currentVersionSummary([$current, $older, $never]),
        );
    }

    public function testThereIsNoSummaryWhileNoVersionIsConfigured(): void
    {
        self::assertNull($this->formatter(null)->currentVersionSummary([UserFactory::createOne(['username' => 'someone'])]));
    }

    private function formatter(?string $currentVersion): TermsAcceptanceLabelFormatter
    {
        return new TermsAcceptanceLabelFormatter(
            self::getContainer()->get(TermsAcceptanceRepository::class),
            new TermsVersion($currentVersion),
            self::getContainer()->get(TranslatorInterface::class),
        );
    }

    private function accept(User $user, TermsAcceptanceKind $kind, ?string $version, string $acceptedAt, ?Hospital $hospital = null): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new TermsAcceptance(
            $entityManager->getReference(User::class, $user->getId()),
            $kind,
            $version,
            'en',
            null,
            new \DateTimeImmutable($acceptedAt),
            $hospital instanceof Hospital ? $entityManager->getReference(Hospital::class, $hospital->getId()) : null,
        ));
        $entityManager->flush();
    }
}
