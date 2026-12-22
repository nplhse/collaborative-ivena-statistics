<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\UI\Console;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:hospital:remove-data` (#1539): previews by default, asks for the hospital's name with `--apply`. The removal
 * itself is covered by `HospitalDataRemovalTest`.
 */
final class RemoveHospitalDataCommandTest extends DatabaseKernelTestCase
{
    public function testThePreviewChangesNothing(): void
    {
        $hospital = $this->hospital();

        $tester = $this->tester();
        $tester->execute(['hospital' => (string) $hospital->getId()]);

        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/allocation\s+access_grants\s+1/', $tester->getDisplay());
        self::assertStringContainsString('Dry run', $tester->getDisplay());
        self::assertFalse($this->reload($hospital)->isDataRemovalPending());
        self::assertNull($this->reload($hospital)->getDataRemovedAt());
    }

    public function testAWrongNameChangesNothing(): void
    {
        $hospital = $this->hospital();

        $tester = $this->tester();
        $tester->setInputs(['Another hospital']);
        $tester->execute(['hospital' => (string) $hospital->getId(), '--apply' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertNotNull($this->reload($hospital)->getOwner());
    }

    public function testTheTypedNameRemovesTheData(): void
    {
        $hospital = $this->hospital();

        $tester = $this->tester();
        $tester->setInputs(['St. Example']);
        $tester->execute(['hospital' => (string) $hospital->getId(), '--apply' => true]);

        $tester->assertCommandIsSuccessful();
        $stored = $this->reload($hospital);
        self::assertNull($stored->getOwner());
        self::assertFalse($stored->isParticipating());
        self::assertNotNull($stored->getDataRemovedAt(), 'the test transport runs the removal at once');
    }

    public function testARunningRemovalIsReported(): void
    {
        $hospital = $this->hospital();
        $hospital->requestDataRemoval(new \DateTimeImmutable('2026-12-10 12:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $tester = $this->tester();
        $tester->execute(['hospital' => (string) $hospital->getId()]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('already running', $tester->getDisplay());
    }

    public function testARemovedPluginWithDataStopsTheRemoval(): void
    {
        $hospital = $this->hospital();
        self::getContainer()->get(Connection::class)->insert('doctrine_migration_versions', ['version' => 'Cois\\Plugin\\Gone\\Migrations\\Version20261201000000', 'executed_at' => '2026-12-01 10:00:00', 'execution_time' => 1]);

        $tester = $this->tester();
        $tester->execute(['hospital' => (string) $hospital->getId(), '--apply' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Cois\\Plugin\\Gone\\Migrations', $tester->getDisplay());
        self::assertNull($this->reload($hospital)->getDataRemovalRequestedAt());
    }

    public function testWithoutInteractionApplyCountsAsTheConfirmation(): void
    {
        $hospital = $this->hospital();

        $tester = $this->tester();
        $tester->execute(['hospital' => (string) $hospital->getId(), '--apply' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('queued as run #', $tester->getDisplay());
        self::assertNotNull($this->reload($hospital)->getDataRemovedAt());
    }

    public function testAnUnknownHospitalFails(): void
    {
        $tester = $this->tester();
        $tester->execute(['hospital' => '999999']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    private function hospital(): Hospital
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $hospital = HospitalFactory::createOne(['name' => 'St. Example', 'owner' => $admin, 'createdBy' => $admin]);
        HospitalAccessGrantFactory::createOne(['hospital' => $hospital, 'createdBy' => $admin]);

        return $hospital;
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::bootKernel())->find('app:hospital:remove-data'));
    }

    private function reload(Hospital $hospital): Hospital
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $stored = $entityManager->find(Hospital::class, $hospital->getId());
        self::assertInstanceOf(Hospital::class, $stored);

        return $stored;
    }
}
