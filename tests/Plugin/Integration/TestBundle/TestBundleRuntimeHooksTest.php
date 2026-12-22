<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\TestBundle;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Plugin\Application\PluginKey;
use App\Plugin\Infrastructure\PluginStatusReader;
use App\Tests\Fixtures\Plugin\InpatientStay\Entity\InpatientStay;
use App\Tests\Fixtures\Plugin\InpatientStay\Message\InpatientStayRecountMessage;
use App\Tests\Fixtures\Plugin\MinimalPlugin\MinimalPluginTestBundle;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\UX\StimulusBundle\AssetMapper\ControllersMapGenerator;

/**
 * What the application provides for running a plugin (#2891, plugin API "Operations contract"), used by the test
 * bundles: a bundle with nothing but PluginBundleInterface, Messenger routing by `#[AsMessage]`, the audit log for a
 * plugin entity, and the AssetMapper path and Stimulus controllers of a bundle.
 */
final class TestBundleRuntimeHooksTest extends DatabaseKernelTestCase
{
    public function testABundleWithOnlyThePluginInterfaceIsAPlugin(): void
    {
        $status = self::getContainer()->get(PluginStatusReader::class)->read();

        $keys = array_map(static fn (PluginKey $key): string => $key->key, $status->keys);
        self::assertContains(MinimalPluginTestBundle::KEY, $keys);
        foreach ($status->problems() as $problem) {
            self::assertStringNotContainsString(MinimalPluginTestBundle::KEY, $problem);
        }
    }

    public function testAsMessageRoutesThePluginMessageToTheTransportOfTheApplication(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new InpatientStayRecountMessage(7));

        $transport = self::getContainer()->get('messenger.transport.async_priority_low');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $sent = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent());
        self::assertContainsEquals(new InpatientStayRecountMessage(7), $sent);
    }

    public function testTheAuditLogRecordsAPluginEntity(): void
    {
        UserFactory::createOne();
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'type' => ImportType::ENCOUNTER, 'status' => ImportStatus::COMPLETED]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $stay = new InpatientStay((int) $hospital->getId(), 1, (int) $import->getId(), null, 'fingerprint', 'case', new \DateTimeImmutable('2026-12-01 10:00'), null, null);
        $entityManager->persist($stay);
        $entityManager->flush();

        $entries = (int) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE entity_class = :class AND entity_id = :id',
            ['class' => InpatientStay::class, 'id' => (string) $stay->getId()],
        );
        self::assertSame(1, $entries);
    }

    public function testTheAssetsAndStimulusControllersOfAPluginAreFound(): void
    {
        self::assertNotNull(self::getContainer()->get(AssetMapperInterface::class)->getAsset('controllers/inpatient-stay-test_controller.js'));

        $generator = self::getContainer()->get('stimulus.asset_mapper.controllers_map_generator');
        self::assertInstanceOf(ControllersMapGenerator::class, $generator);
        self::assertArrayHasKey('inpatient-stay-test', $generator->getControllersMap());
    }
}
