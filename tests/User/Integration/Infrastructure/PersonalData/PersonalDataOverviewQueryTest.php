<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\PersonalData;

use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\PersonalData\PersonalDataCategory;
use App\User\Application\PersonalData\PersonalDataTreatment;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Query\PersonalDataOverviewQuery;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The personal data overview of one account (#1576): one account "alice" with a display name, two-factor
 * authentication with two backup codes, access to one hospital, one accepted version of the terms and two table
 * settings; every expected value can be read from the fixture.
 */
final class PersonalDataOverviewQueryTest extends DatabaseKernelTestCase
{
    use EncounterDataFixtures;

    public function testTheValuesAndRecordsOfTheAccountByCategory(): void
    {
        $other = UserFactory::createOne(['username' => 'other']);
        $alice = UserFactory::createOne([
            'username' => 'alice',
            'email' => 'alice@example.test',
            'displayName' => 'Alice Example',
            'locale' => 'de',
            'isVerified' => true,
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
            'createdAt' => new \DateTimeImmutable('2026-11-01 10:00:00'),
        ]);
        $alice->enableTotpAuthentication('encrypted', 'SECRET', ['hash-1', 'hash-2'], new \DateTimeImmutable('2026-11-02 09:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $hospital = HospitalFactory::createOne(['name' => 'Hospital A', 'owner' => $other, 'createdBy' => $other]);
        HospitalAccessGrantFactory::createOne(['hospital' => $hospital, 'user' => $alice, 'createdBy' => $other]);
        $connection = self::getContainer()->get(Connection::class);
        $aliceId = (int) $alice->getId();
        $connection->insert('terms_acceptance', ['user_id' => $aliceId, 'kind' => 'terms', 'terms_version' => '2', 'accepted_at' => '2026-11-03 10:00:00', 'locale' => 'de', 'content_hash' => str_repeat('a', 64)]);
        foreach (['imports', 'allocations'] as $table) {
            $connection->insert('data_table_preference', ['user_id' => $aliceId, 'table_key' => $table, 'configuration' => '{}', 'created_at' => '2026-11-03 10:00:00', 'updated_at' => '2026-11-03 10:00:00']);
        }
        $connection->insert('user_whats_new_item_click', ['user_id' => $aliceId, 'release_key' => 'v0.3', 'item_key' => 'two_factor', 'clicked_at' => '2026-11-03 11:00:00']);

        $categories = [];
        foreach (self::getContainer()->get(PersonalDataOverviewQuery::class)->forAccount($aliceId) as $category) {
            $categories[$category->key] = $category;
        }

        self::assertSame(['account', 'sign_in', 'access', 'consents', 'settings', 'contributions', 'decisions', 'audit'], array_keys($categories));
        self::assertSame([
            'account_number' => $aliceId,
            'username' => 'alice',
            'email' => 'alice@example.test',
            'display_name' => 'Alice Example',
            'locale' => 'de',
            'verified' => true,
        ], array_diff_key($categories['account']->values, ['registered_at' => true]));
        self::assertEquals(new \DateTimeImmutable('2026-11-01 10:00:00'), $categories['account']->values['registered_at']);
        self::assertSame(PersonalDataTreatment::Replaced, $categories['account']->treatment);

        self::assertSame(['login_link', 'two_factor', 'two_factor_since', 'backup_codes_left'], array_keys($categories['sign_in']->values));
        self::assertTrue($categories['sign_in']->values['two_factor']);
        self::assertSame(2, $categories['sign_in']->values['backup_codes_left']);

        self::assertSame(['ROLE_PARTICIPANT', 'ROLE_USER'], $categories['access']->values['roles']);
        self::assertSame(['Hospital A'], $categories['access']->values['hospital_access']);
        self::assertSame([], $categories['access']->values['responsible_for']);
        self::assertSame(['hospital_access' => 1], $categories['access']->records, 'the one hospital access grant');

        self::assertSame([['kind' => 'terms', 'version' => '2', 'accepted_at' => '2026-11-03 10:00:00', 'hospital' => null]], $categories['consents']->values['terms']);
        self::assertSame(['terms' => 1], $categories['consents']->records);
        self::assertSame(['table_settings' => 2, 'whats_new_items' => 1], $categories['settings']->records, 'the two table settings and the opened item of the What\'s new card');
        self::assertSame(PersonalDataTreatment::Kept, $categories['contributions']->treatment);
    }

    public function testAnEncounterGrantForOnePluginNamesItsPlugin(): void
    {
        // #2900: the grant for all plugins shows the hospital, a grant for one plugin adds its key.
        $other = UserFactory::createOne(['username' => 'other']);
        $alice = UserFactory::createOne(['username' => 'alice']);
        $hospital = HospitalFactory::createOne(['name' => 'Hospital A', 'owner' => $other, 'createdBy' => $other]);
        $connection = self::getContainer()->get(Connection::class);
        foreach ([null, 'ed_visit'] as $pluginKey) {
            $connection->insert('encounter_access_grant', [
                'hospital_id' => $hospital->getId(), 'user_id' => $alice->getId(), 'plugin_key' => $pluginKey,
                'can_upload' => 'false', 'can_review' => 'false', 'can_view_cases' => 'true', 'created_at' => '2026-11-03 10:00:00',
            ]);
        }

        $access = null;
        foreach (self::getContainer()->get(PersonalDataOverviewQuery::class)->forAccount((int) $alice->getId()) as $category) {
            $access = 'access' === $category->key ? $category : $access;
        }

        self::assertSame(['Hospital A', 'Hospital A (ed_visit)'], $access?->values['encounter_access']);
    }

    public function testARowReferringThroughSeveralColumnsCountsOnce(): void
    {
        $alice = UserFactory::createOne();
        HospitalFactory::createOne(['owner' => $alice, 'createdBy' => $alice, 'updatedBy' => $alice]);

        $categories = self::getContainer()->get(PersonalDataOverviewQuery::class)->forAccount((int) $alice->getId());

        self::assertSame(['responsible_hospitals' => 1], $categories[2]->records);
        // The factory also creates master data (state, dispatch area) with a random creator, so only this kind is checked.
        self::assertSame(1, $categories[6]->records['hospital_changes'] ?? null, 'created and changed by alice: one hospital');
    }

    public function testRecordsOfPluginsAreCountedPerPlugin(): void
    {
        // Alice wrote two notes in one test plugin, decided one visit in the other and assigned two encounters in the core.
        $aliceId = (int) UserFactory::createOne()->getId();
        $hospital = $this->encounterHospital();
        $import = $this->encounterImport($hospital, 'visits');
        $encounters = [$this->insertTestVisit($hospital, $import, 'a', 'A'), $this->insertTestVisit($hospital, $import, 'b', 'B')];
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE encounter SET allocation_assigned_by_id = ?', [$aliceId]);
        $connection->executeStatement('UPDATE test_visit SET decided_by_id = ? WHERE encounter_id = ?', [$aliceId, $encounters[0]]);
        foreach (['First note', 'Second note'] as $note) {
            $connection->insert('test_hospital_note', ['hospital_id' => $hospital->getId(), 'author_id' => $aliceId, 'note' => $note]);
        }

        $categories = [];
        foreach (self::getContainer()->get(PersonalDataOverviewQuery::class)->forAccount($aliceId) as $category) {
            $categories[$category->key] = $category;
        }

        self::assertSame(['hospital_notes_test' => ['plugin_entries' => 2]], $categories['contributions']->pluginRecords);
        self::assertSame(2, $categories['contributions']->records['plugin_entries'] ?? null);
        self::assertSame(['inpatient_stay' => ['encounter_decisions' => 1]], $categories['decisions']->pluginRecords);
        self::assertSame(3, $categories['decisions']->records['encounter_decisions'] ?? null, 'the total: two of the core, one of the plugin');
        self::assertSame(2, $categories['decisions']->applicationRecords()['encounter_decisions'] ?? null);
    }

    public function testOwnTextsHoldOnlyWhatThePersonWrote(): void
    {
        $alice = UserFactory::createOne();
        $other = UserFactory::createOne();
        $connection = self::getContainer()->get(Connection::class);
        foreach ([[$alice, 'Mine.', '2026-11-05 10:00:00'], [$other, 'Not mine.', '2026-11-06 10:00:00']] as [$user, $message, $at]) {
            $connection->insert('feedback', ['category' => 'other', 'message' => $message, 'status' => 'new', 'created_at' => $at, 'submitted_by_id' => $user->getId(), 'page_url' => '/', 'classification' => 'pending']);
        }

        $texts = self::getContainer()->get(PersonalDataOverviewQuery::class)->ownTexts((int) $alice->getId());

        self::assertSame([['text' => 'Mine.', 'written_at' => '2026-11-05 10:00:00']], $texts['feedback']);
        self::assertSame([], $texts['blog_comments']);
        self::assertSame([], $texts['data_request_comments']);
        self::assertSame([], $texts['assignment_requests']);
    }

    public function testNoSecretIsAValue(): void
    {
        $alice = UserFactory::createOne(['password' => 'a-known-password']);
        $alice->enableTotpAuthentication('encrypted-secret', 'PLAINSECRET', ['backup-hash'], new \DateTimeImmutable('2026-11-02 09:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $hash = (string) self::getContainer()->get(Connection::class)->fetchOne('SELECT password FROM "user" WHERE id = :id', ['id' => $alice->getId()]);

        $export = serialize(array_map(static fn (PersonalDataCategory $category): array => $category->values, self::getContainer()->get(PersonalDataOverviewQuery::class)->forAccount((int) $alice->getId())));

        foreach ([$hash, 'encrypted-secret', 'PLAINSECRET', 'backup-hash', 'a-known-password'] as $secret) {
            self::assertStringNotContainsString($secret, $export);
        }
    }
}
