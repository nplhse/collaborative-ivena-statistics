<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Infrastructure\HospitalDataRemoval;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Plugin\Contract\PersonalDataKind;
use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Domain\Entity\RegisteredPlugin;
use App\Plugin\Infrastructure\HospitalDataRemoval\RemovedPluginHospitalDataParticipant;
use App\Plugin\Infrastructure\PluginDataTables;
use App\Shared\Application\Plugin\PluginDataTablesInterface;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A plugin removed with its data kept (#2888): its tables stay without code, and only the stored list names them. The
 * tables are created in the test transaction, which rolls them back.
 */
final class RemovedPluginHospitalDataParticipantTest extends DatabaseKernelTestCase
{
    private const string AUDITED = 'Gone\Entity\GoneCase';

    public function testRemovesTheRowsOfTheHospitalAndEmptiesTheirAuditChanges(): void
    {
        [$hospitalId, $otherId, $userId] = $this->removedPluginWithData();
        $participant = self::getContainer()->get(RemovedPluginHospitalDataParticipant::class);

        self::assertSame(['gone_plugin_gone_item' => 3, 'gone_plugin_gone_case' => 2], $participant->countForHospital($hospitalId));
        self::assertSame(['gone_plugin_gone_item' => 3, 'gone_plugin_gone_case' => 2], $participant->removeForHospital($hospitalId));

        $connection = self::getContainer()->get(Connection::class);
        self::assertSame([$otherId], array_map(intval(...), $connection->fetchFirstColumn('SELECT DISTINCT hospital_id FROM gone_case')));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM gone_item'));
        self::assertSame(
            ['[]', '{"note":{"old":"A","new":"B"}}'],
            $connection->fetchFirstColumn('SELECT changes::text FROM audit_log WHERE entity_class = :class ORDER BY id', ['class' => self::AUDITED]),
            'the audit changes of the removed case are emptied, those of the other hospital stay',
        );
        self::assertSame(['gone_plugin_gone_item' => 0, 'gone_plugin_gone_case' => 0], $participant->removeForHospital($hospitalId), 'a second run removes nothing more');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM "user" WHERE id = ?', [$userId]), 'the account stays');
    }

    public function testThePersonColumnsOfARemovedPluginAreReferences(): void
    {
        $this->removedPluginWithData();

        self::assertSame(['gone_case.created_by_id' => 'encounter_decisions'], self::getContainer()->get(PluginDataTablesInterface::class)->personalDataReferences()['gone_plugin'] ?? null);
    }

    public function testATableDroppedByHandIsLeftOut(): void
    {
        [$hospitalId] = $this->removedPluginWithData();
        self::getContainer()->get(Connection::class)->executeStatement('DROP TABLE gone_item');

        self::assertSame(['gone_plugin_gone_case' => 2], self::getContainer()->get(RemovedPluginHospitalDataParticipant::class)->countForHospital($hospitalId));
    }

    /**
     * @return array{int, int, int} the hospital, another hospital and the account
     */
    private function removedPluginWithData(): array
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('CREATE TABLE gone_case (id SERIAL PRIMARY KEY, hospital_id INT NOT NULL REFERENCES hospital (id) ON DELETE CASCADE, created_by_id INT REFERENCES "user" (id) ON DELETE SET NULL)');
        $connection->executeStatement('CREATE TABLE gone_item (id SERIAL PRIMARY KEY, case_id INT NOT NULL REFERENCES gone_case (id) ON DELETE CASCADE)');

        $hospital = (int) HospitalFactory::createOne()->getId();
        $other = (int) HospitalFactory::createOne()->getId();
        $user = (int) UserFactory::createOne()->getId();

        $cases = [];
        foreach ([$hospital, $hospital, $other] as $owner) {
            $cases[] = (int) $connection->fetchOne('INSERT INTO gone_case (hospital_id, created_by_id) VALUES (?, ?) RETURNING id', [$owner, $user]);
        }
        foreach ([$cases[0], $cases[0], $cases[1], $cases[2]] as $case) {
            $connection->executeStatement('INSERT INTO gone_item (case_id) VALUES (?)', [$case]);
        }
        foreach ([$cases[0], $cases[2]] as $case) {
            $connection->executeStatement(
                "INSERT INTO audit_log (occurred_at, request_id, actor_id, origin, action, entity_class, entity_id, changes, metadata)
                 VALUES (NOW(), 'req', NULL, 'http', 'update', :class, :id, :changes, NULL)",
                ['class' => self::AUDITED, 'id' => (string) $case, 'changes' => '{"note":{"old":"A","new":"B"}}'],
            );
        }

        $plugin = new RegisteredPlugin('gone_plugin', 'acme/gone-plugin');
        $plugin->recordDataTables(array_map(PluginDataTables::normalize(...), [
            PluginDataTable::onParent('gone_item', 'gone_case', 'case_id'),
            PluginDataTable::withHospital('gone_case', personColumns: ['created_by_id' => PersonalDataKind::DataPreparationDecision], auditedEntity: self::AUDITED),
        ]));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($plugin);
        $entityManager->flush();

        return [$hospital, $other, $user];
    }
}
