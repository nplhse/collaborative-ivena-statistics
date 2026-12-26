<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\TestBundle;

use App\Allocation\Application\HospitalDataRemoval\HospitalDataRemover;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Tests\Fixtures\Plugin\HospitalNotes\HospitalNotesHospitalDataRemover;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A plugin without encounter schema takes part in the hospital data removal and the account removal with the
 * participants of the Shared context (#2894, HospitalNotesTestBundle).
 */
final class PluginRemovalParticipantsTest extends DatabaseKernelTestCase
{
    public function testTheHospitalDataRemovalRunsTheStepOfThePluginWithItsLabel(): void
    {
        $container = self::getContainer();
        $hospital = HospitalFactory::createOne();
        $other = HospitalFactory::createOne();
        $this->note((int) $hospital->getId(), null, null);
        $this->note((int) $hospital->getId(), null, null);
        $this->note((int) $other->getId(), null, null);

        self::assertContains('hospital_notes_test', $container->get(HospitalDataRemover::class)->stepKeys());
        self::assertSame(['notes' => 2], $container->get(HospitalDataRemover::class)->preview($hospital)['hospital_notes_test'] ?? null);
        self::assertSame('Notizen (Test)', ($container->get(HospitalDataRemover::class)->stepLabels()['hospital_notes_test'] ?? null)?->trans($container->get(TranslatorInterface::class), 'de'));

        // The preview above shows that the container runs the participant; the removal itself is called directly.
        $participant = new HospitalNotesHospitalDataRemover($container->get(Connection::class));
        self::assertSame(['notes' => 2], $participant->removeForHospital((int) $hospital->getId()));
        self::assertSame(['notes' => 0], $participant->removeForHospital((int) $hospital->getId()), 'a second run removes nothing more');
        self::assertSame(1, (int) $container->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM test_hospital_note'));
    }

    public function testTheAccountRemovalClearsTheSignatureOfTheAccountOnly(): void
    {
        $hospitalId = (int) HospitalFactory::createOne()->getId();
        $alice = UserFactory::createOne();
        $bob = UserFactory::createOne();
        $admin = UserFactory::new()->asAdmin()->create();
        $this->note($hospitalId, (int) $alice->getId(), 'Alice Example');
        $this->note($hospitalId, (int) $bob->getId(), 'Bob Example');

        self::getContainer()->get(AccountRemover::class)->remove($alice, AccountRemovalTrigger::Admin, $admin);

        self::assertSame(
            [['author_id' => $alice->getId(), 'signed_as' => null], ['author_id' => $bob->getId(), 'signed_as' => 'Bob Example']],
            self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT author_id, signed_as FROM test_hospital_note ORDER BY id'),
            'the note and its reference to the account stay',
        );
    }

    private function note(int $hospitalId, ?int $authorId, ?string $signedAs): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO test_hospital_note (hospital_id, author_id, signed_as, note) VALUES (?, ?, ?, ?)',
            [$hospitalId, $authorId, $signedAs, 'A note'],
        );
    }
}
