<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\UI\Http\Presenter;

use App\Import\Application\Contracts\ImportRunLookupInterface;
use App\Import\Application\DTO\ImportDurationForecast;
use App\Import\Application\Service\ImportCurrentStatus;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\UI\Http\Presenter\ImportStatusPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ImportStatusPresenterTest extends TestCase
{
    #[DataProvider('stepStateProvider')]
    public function testBuildsExpectedStepStates(ImportStatus $status, string $activeStepKey, string $activeStepLabel, string $stepsModifier): void
    {
        $import = new Import()
            ->setStatus($status)
            ->setRowCount(100);

        $importReflection = new \ReflectionProperty(Import::class, 'id');
        $importReflection->setValue($import, 42);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/import/42');

        $presenter = new ImportStatusPresenter($translator, $urlGenerator, new ImportCurrentStatus($this->createStub(ImportRunLookupInterface::class)));
        $view = $presenter->present($import, null);

        self::assertSame($stepsModifier, $view['stepsModifier']);
        self::assertCount(3, $view['steps']);
        self::assertSame('done', $view['steps'][0]['state']);

        $activeSteps = array_filter($view['steps'], static fn (array $step): bool => 'active' === $step['state']);
        self::assertCount(1, $activeSteps);
        self::assertSame($activeStepKey, array_first($activeSteps)['key']);
        self::assertSame($activeStepLabel, array_first($activeSteps)['label']);
    }

    public function testCompletedImportIsFinalWithEarlierStepsDone(): void
    {
        $import = new Import()
            ->setStatus(ImportStatus::COMPLETED)
            ->setRowCount(100);
        new \ReflectionProperty(Import::class, 'id')->setValue($import, 42);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/import/42');
        $presenter = new ImportStatusPresenter($translator, $urlGenerator, new ImportCurrentStatus($this->createStub(ImportRunLookupInterface::class)));

        $view = $presenter->present($import, null);

        self::assertSame('completed', $view['status']);
        self::assertTrue($view['isFinal']);
        self::assertSame(['done', 'done', 'active'], array_column($view['steps'], 'state'));
        self::assertSame('import.processing.step.result.completed', $view['steps'][2]['label']);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function durationNotes(): iterable
    {
        yield 'less than one minute' => [59, 0, 'import.processing.duration.expected 0'];
        yield 'one minute' => [60, 0, 'import.processing.duration.expected 1'];
        yield 'rounded up' => [61, 0, 'import.processing.duration.expected 2'];
        yield 'late' => [60, 120, 'import.processing.duration.late'];
    }

    #[DataProvider('durationNotes')]
    public function testTheDurationNoteShowsWholeMinutesOrThatTheImportIsLate(int $expectedSeconds, int $elapsedSeconds, string $note): void
    {
        $import = new Import()->setStatus(ImportStatus::PENDING);
        new \ReflectionProperty(Import::class, 'id')->setValue($import, 42);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id, array $parameters): string => implode(' ', [$id, ...$parameters]));
        $forecast = ImportDurationForecast::fromRecentRuns(array_fill(0, 5, ['fileSize' => 1, 'seconds' => $expectedSeconds]), 1, $elapsedSeconds);

        $view = new ImportStatusPresenter($translator, $this->createStub(UrlGeneratorInterface::class), new ImportCurrentStatus($this->createStub(ImportRunLookupInterface::class)))->present($import, $forecast);

        self::assertSame($note, $view['durationNote']);
    }

    /**
     * @return array<string, array{status: ImportStatus, activeStepKey: string, activeStepLabel: string, stepsModifier: string}>
     */
    public static function stepStateProvider(): array
    {
        return [
            'PENDING' => ['status' => ImportStatus::PENDING, 'activeStepKey' => 'processing', 'activeStepLabel' => 'import.processing.step.waiting', 'stepsModifier' => 'green'],
            'RUNNING' => ['status' => ImportStatus::RUNNING, 'activeStepKey' => 'processing', 'activeStepLabel' => 'import.processing.step.processing', 'stepsModifier' => 'green'],
            'COMPLETED' => ['status' => ImportStatus::COMPLETED, 'activeStepKey' => 'result', 'activeStepLabel' => 'import.processing.step.result.completed', 'stepsModifier' => 'green'],
            'PARTIAL' => ['status' => ImportStatus::PARTIAL, 'activeStepKey' => 'result', 'activeStepLabel' => 'import.processing.step.result.partial', 'stepsModifier' => 'yellow'],
            'FAILED' => ['status' => ImportStatus::FAILED, 'activeStepKey' => 'result', 'activeStepLabel' => 'import.processing.step.result.failed', 'stepsModifier' => 'red'],
        ];
    }
}
