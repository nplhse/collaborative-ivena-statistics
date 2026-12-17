<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Matching;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Event\EncountersImported;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Domain\Entity\Import;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\Poc\InpatientStayPoc;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Application\Message\MatchEncountersMessage;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitFileBuilder;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitImportRunner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The matcher runs after imports that change ED visits (MatchAfterImportListener, EncounterMatchDataRemover, ADR 030),
 * not after an import of an attaching schema: a stay of the test bundle `inpatient_stay` adds no encounter, and
 * deleting stays frees no hospital-day. Hospital H has the ED visits A, B and C of InpatientStayPoc; the stay file is
 * InpatientStayPoc::stays().
 */
#[ResetDatabase]
final class MatchAfterAttachingImportTest extends KernelTestCase
{
    use EdVisitImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $uploader;

    /** @var \ArrayObject<int, EncountersImported> */
    private \ArrayObject $events;

    /** @var \ArrayObject<int, MatchEncountersMessage> */
    private \ArrayObject $messages;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload, EncounterGrantAction::Review]);
        $this->uploadEncounterFile($this->hospital, $this->uploader, $this->visits(), 'ed visits');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testAStayImportQueuesNoMatcherRun(): void
    {
        $this->recordMatching();

        $this->uploadEncounterFile($this->hospital, $this->uploader, InpatientStayPoc::stays(), 'stays', schema: InpatientStayDimension::SCHEMA);

        self::assertCount(0, $this->events, 'A stay adds no encounter, so no matching is announced.');
        self::assertCount(0, $this->messages);
    }

    public function testDeletingAStayImportQueuesNoMatcherRun(): void
    {
        $stayImportId = $this->uploadEncounterFile($this->hospital, $this->uploader, InpatientStayPoc::stays(), 'stays', schema: InpatientStayDimension::SCHEMA);
        $this->recordMatching();

        $this->deleteImport($stayImportId);

        self::assertCount(0, $this->messages);
    }

    public function testAVisitImportStillQueuesAMatcherRun(): void
    {
        $this->uploadEncounterFile($this->hospital, $this->uploader, InpatientStayPoc::stays(), 'stays', schema: InpatientStayDimension::SCHEMA);
        $this->recordMatching();

        $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()->visit('D', '2026-10-13T08:15')->build(), 'more visits');

        self::assertCount(1, $this->events);
        self::assertCount(1, $this->messages);
    }

    private function recordMatching(): void
    {
        $this->events = new \ArrayObject();
        $this->messages = new \ArrayObject();
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(EncountersImported::class, function (EncountersImported $event): void {
            $this->events[] = $event;
        });
        $dispatcher->addListener(SendMessageToTransportsEvent::class, function (SendMessageToTransportsEvent $event): void {
            $message = $event->getEnvelope()->getMessage();
            if ($message instanceof MatchEncountersMessage) {
                $this->messages[] = $message;
            }
        });
    }

    private function deleteImport(int $importId): void
    {
        $service = self::getContainer()->get(ImportDeletionService::class);
        self::assertInstanceOf(ImportDeletionService::class, $service);
        $this->entityManager()->clear();
        $import = $this->entityManager()->find(Import::class, $importId);
        self::assertInstanceOf(Import::class, $import);
        $service->delete($import);
    }

    /** The visits A, B and C of the proof as ED visits. */
    private function visits(): string
    {
        return EdVisitFileBuilder::create()
            ->visit('A', '2026-10-12T08:15', 'A')
            ->visit('B', '2026-10-12T09:15', 'BC')
            ->visit('C', '2026-10-12T15:40', 'BC')
            ->build();
    }
}
