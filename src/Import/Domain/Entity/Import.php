<?php

declare(strict_types=1);

namespace App\Import\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Import\Domain\Enum\ImportExportPeriodSource;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportDataCoverage;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Shared\Domain\Traits\Blamable;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use App\User\Domain\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Uid\Uuid;

#[Audit\Audited]
#[ORM\Entity(repositoryClass: ImportRepository::class)]
#[ORM\HasLifecycleCallbacks()]
class Import implements \Stringable
{
    use Blamable;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Hospital $hospital = null;

    #[ORM\Column(enumType: ImportStatus::class)]
    private ?ImportStatus $status = null;

    #[ORM\Column(enumType: ImportType::class)]
    private ?ImportType $type = null;

    #[ORM\Column(length: 255)]
    private ?string $filePath = null;

    #[ORM\Column(length: 255)]
    private ?string $fileExtension = null;

    #[ORM\Column(length: 255)]
    private ?string $fileMimeType = null;

    #[ORM\Column]
    private ?int $fileSize = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $fileChecksum = null;

    #[ORM\Column]
    private ?int $rowCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $rowsPassed = null;

    #[ORM\Column(nullable: true)]
    private ?int $rowsRejected = null;

    #[ORM\Column(nullable: true)]
    private ?int $rowsDeduplicated = null;

    #[ORM\Column(nullable: true)]
    private ?int $rowsDeduplicatedDiscarded = null;

    #[ORM\Column(nullable: true)]
    private ?int $rowsDeduplicatedReplaced = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $rejectFilePath = null;

    #[ORM\Column]
    private ?int $runCount = null;

    #[ORM\Column]
    private ?int $runTime = null;

    /** The run whose results this import currently accepts (ADR 016). Null for imports processed before runs existed. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $currentRunId = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $exportStartsAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $exportEndsAt = null;

    #[ORM\Column(length: 16, nullable: true, enumType: ImportExportPeriodSource::class)]
    private ?ImportExportPeriodSource $exportPeriodSource = null;

    /**
     * Derived summary of the days the imported records cover (see ImportDataCoverage).
     * Null until the import finished once with this feature.
     *
     * @var array<string, mixed>|null
     */
    #[Audit\AuditIgnore]
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $dataCoverage = null;

    /**
     * Format facts of the source file (see ImportFileFormatProfile, #1993), written whenever a run reads the file.
     * Null until a run read the file with this feature.
     *
     * @var array<string, mixed>|null
     */
    #[Audit\AuditIgnore]
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $formatProfile = null;

    /**
     * When the raw data retention removed the source file and the rejected rows (#1574). The import, its counts and
     * its allocations stay; the source file can no longer be downloaded or reprocessed.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $rawDataRemovedAt = null;

    /**
     * Classified reject reasons as counts (ImportRejectReasonCounts), kept when the rejected rows were removed, so the
     * import quality page stays the same. Null while the rows are there.
     *
     * @var array<string, mixed>|null
     *
     * @psalm-suppress UnusedProperty Doctrine-mapped; read by ImportQualityQuery via DBAL.
     */
    #[Audit\AuditIgnore]
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $rejectReasonCounts = null;

    /**
     * The target hospital was chosen through the development-only hospital override (#878).
     * The rows stay operational data; the override only replaced the hospital assignment.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $hospitalOverride = false;

    /**
     * Rows of other hospitals, rows with unknown IVENA short names and a name assigned by the import, found by the last run of an allocation or closure
     * import (ImportShortNameReport, #2647, #2669). Null for other import types and before a run with this feature.
     *
     * @var array<string, mixed>|null
     */
    #[Audit\AuditIgnore]
    #[ORM\Column(type: Types::JSONB, nullable: true)]
    private ?array $shortNameReport = null;

    /**
     * Hospital label of the source file that the development override replaced, when one conflicted.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $hospitalOverrideSourceLabel = null;

    /**
     * Created with "import for another hospital" from the stored file of another import, which also holds the rows of
     * other hospitals. Only an owner who created this import may download the file (#3287, #3403).
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $copiedFromOtherHospital = false;

    #[ORM\Column()]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false)]
    protected ?User $createdBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true)]
    protected ?User $updatedBy = null;

    public function __construct()
    {
        $this->createdAt = Clock::get()->now();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getHospital(): ?Hospital
    {
        return $this->hospital;
    }

    public function setHospital(?Hospital $hospital): static
    {
        $this->hospital = $hospital;

        return $this;
    }

    public function getStatus(): ?ImportStatus
    {
        return $this->status;
    }

    public function setStatus(ImportStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function isFinalStatus(): bool
    {
        return $this->status?->isFinal() ?? false;
    }

    public function getType(): ?ImportType
    {
        return $this->type;
    }

    public function setType(ImportType $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getFilePath(): ?string
    {
        return $this->filePath;
    }

    public function setFilePath(string $filePath): static
    {
        $this->filePath = $filePath;

        return $this;
    }

    public function getFileExtension(): ?string
    {
        return $this->fileExtension;
    }

    public function setFileExtension(string $fileExtension): static
    {
        $this->fileExtension = $fileExtension;

        return $this;
    }

    public function getFileMimeType(): ?string
    {
        return $this->fileMimeType;
    }

    public function setFileMimeType(string $fileMimeType): static
    {
        $this->fileMimeType = $fileMimeType;

        return $this;
    }

    public function getFileSize(): ?int
    {
        return $this->fileSize;
    }

    public function setFileSize(int $fileSize): static
    {
        $this->fileSize = $fileSize;

        return $this;
    }

    public function getFileChecksum(): ?string
    {
        return $this->fileChecksum;
    }

    public function setFileChecksum(?string $fileChecksum): static
    {
        $this->fileChecksum = $fileChecksum;

        return $this;
    }

    public function getRowCount(): ?int
    {
        return $this->rowCount;
    }

    public function setRowCount(int $rowCount): static
    {
        $this->rowCount = $rowCount;

        return $this;
    }

    public function getRowsPassed(): ?int
    {
        return $this->rowsPassed;
    }

    public function setRowsPassed(?int $rowsPassed): static
    {
        $this->rowsPassed = $rowsPassed;

        return $this;
    }

    public function getRowsRejected(): ?int
    {
        return $this->rowsRejected;
    }

    public function setRowsRejected(?int $rowsRejected): static
    {
        $this->rowsRejected = $rowsRejected;

        return $this;
    }

    public function getRowsDeduplicated(): ?int
    {
        return $this->rowsDeduplicated;
    }

    public function setRowsDeduplicated(?int $rowsDeduplicated): static
    {
        $this->rowsDeduplicated = $rowsDeduplicated;

        return $this;
    }

    public function getRowsDeduplicatedDiscarded(): ?int
    {
        return $this->rowsDeduplicatedDiscarded;
    }

    public function setRowsDeduplicatedDiscarded(?int $rowsDeduplicatedDiscarded): static
    {
        $this->rowsDeduplicatedDiscarded = $rowsDeduplicatedDiscarded;

        return $this;
    }

    public function getRowsDeduplicatedReplaced(): ?int
    {
        return $this->rowsDeduplicatedReplaced;
    }

    public function setRowsDeduplicatedReplaced(?int $rowsDeduplicatedReplaced): static
    {
        $this->rowsDeduplicatedReplaced = $rowsDeduplicatedReplaced;

        return $this;
    }

    public function getRejectFilePath(): ?string
    {
        return $this->rejectFilePath;
    }

    public function setRejectFilePath(?string $rejectFilePath): static
    {
        $this->rejectFilePath = $rejectFilePath;

        return $this;
    }

    public function getRunCount(): ?int
    {
        return $this->runCount;
    }

    public function setRunCount(int $runCount): static
    {
        $this->runCount = $runCount;

        return $this;
    }

    public function getRunTime(): ?int
    {
        return $this->runTime;
    }

    public function setRunTime(int $runTime): static
    {
        $this->runTime = $runTime;

        return $this;
    }

    public function getCurrentRunId(): ?Uuid
    {
        return $this->currentRunId;
    }

    public function setCurrentRunId(?Uuid $currentRunId): static
    {
        $this->currentRunId = $currentRunId;

        return $this;
    }

    public function getExportStartsAt(): ?\DateTimeImmutable
    {
        return $this->exportStartsAt;
    }

    public function setExportStartsAt(?\DateTimeImmutable $exportStartsAt): static
    {
        $this->exportStartsAt = $exportStartsAt;

        return $this;
    }

    public function getExportEndsAt(): ?\DateTimeImmutable
    {
        return $this->exportEndsAt;
    }

    public function setExportEndsAt(?\DateTimeImmutable $exportEndsAt): static
    {
        $this->exportEndsAt = $exportEndsAt;

        return $this;
    }

    public function getExportPeriodSource(): ?ImportExportPeriodSource
    {
        return $this->exportPeriodSource;
    }

    public function setExportPeriodSource(?ImportExportPeriodSource $exportPeriodSource): static
    {
        $this->exportPeriodSource = $exportPeriodSource;

        return $this;
    }

    /**
     * Stores a period derived from the imported rows. A manually maintained period is kept.
     *
     * @return bool true when the stored period changed
     */
    public function applyDerivedExportPeriod(?\DateTimeImmutable $startsAt, ?\DateTimeImmutable $endsAt): bool
    {
        if (ImportExportPeriodSource::MANUAL === $this->exportPeriodSource) {
            return false;
        }
        if (!$startsAt instanceof \DateTimeImmutable || !$endsAt instanceof \DateTimeImmutable) {
            $startsAt = null;
            $endsAt = null;
        }
        // DERIVED without a period records that the import has no rows to derive from.
        $source = ImportExportPeriodSource::DERIVED;
        $changed = $this->exportStartsAt?->format('Y-m-d H:i:s') !== $startsAt?->format('Y-m-d H:i:s')
            || $this->exportEndsAt?->format('Y-m-d H:i:s') !== $endsAt?->format('Y-m-d H:i:s')
            || $this->exportPeriodSource !== $source;
        if (!$changed) {
            return false;
        }
        $this->exportStartsAt = $startsAt;
        $this->exportEndsAt = $endsAt;
        $this->exportPeriodSource = $source;

        return true;
    }

    public function isHospitalOverride(): bool
    {
        return $this->hospitalOverride;
    }

    public function setHospitalOverride(bool $hospitalOverride): static
    {
        $this->hospitalOverride = $hospitalOverride;

        return $this;
    }

    public function getHospitalOverrideSourceLabel(): ?string
    {
        return $this->hospitalOverrideSourceLabel;
    }

    public function setHospitalOverrideSourceLabel(?string $hospitalOverrideSourceLabel): static
    {
        $this->hospitalOverrideSourceLabel = $hospitalOverrideSourceLabel;

        return $this;
    }

    public function isCopiedFromOtherHospital(): bool
    {
        return $this->copiedFromOtherHospital;
    }

    public function setCopiedFromOtherHospital(bool $copiedFromOtherHospital): static
    {
        $this->copiedFromOtherHospital = $copiedFromOtherHospital;

        return $this;
    }

    public function getDataCoverage(): ?ImportDataCoverage
    {
        return ImportDataCoverage::fromArray($this->dataCoverage);
    }

    /**
     * @param array<string, mixed> $rejectReasonCounts the classified reject reasons as counts, from before the removal
     */
    public function markRawDataRemoved(\DateTimeImmutable $removedAt, array $rejectReasonCounts): void
    {
        $this->rawDataRemovedAt = $removedAt;
        $this->rejectReasonCounts = $rejectReasonCounts;
    }

    public function getRawDataRemovedAt(): ?\DateTimeImmutable
    {
        return $this->rawDataRemovedAt;
    }

    public function getFormatProfile(): ?ImportFileFormatProfile
    {
        return ImportFileFormatProfile::fromArray($this->formatProfile);
    }

    public function applyFormatProfile(?ImportFileFormatProfile $profile): void
    {
        $data = $profile?->toArray();
        // Loose comparison: jsonb does not keep the key order, so an unchanged profile causes no update.
        if ($data != $this->formatProfile) {
            $this->formatProfile = $data;
        }
    }

    /**
     * @return bool true when the stored summary changed
     */
    public function applyDataCoverage(?ImportDataCoverage $coverage): bool
    {
        $data = $coverage?->toArray();
        // Loose comparison: jsonb does not keep the key order.
        if ($data == $this->dataCoverage) {
            return false;
        }
        $this->dataCoverage = $data;

        return true;
    }

    public function getShortNameReport(): ?ImportShortNameReport
    {
        return ImportShortNameReport::fromArray($this->shortNameReport);
    }

    public function applyShortNameReport(?ImportShortNameReport $report): void
    {
        $data = $report?->toArray();
        // Loose comparison: jsonb does not keep the key order.
        if ($data != $this->shortNameReport) {
            $this->shortNameReport = $data;
        }
    }

    /** The name this import assigned to its hospital, while the import is new enough to show it as a notice (#3453). */
    public function getRecentlyAssignedShortName(\DateTimeImmutable $now): ?string
    {
        return $now < $this->createdAt->modify('+7 days') ? $this->getShortNameReport()?->assignedName : null;
    }

    public function dismissAssignedShortName(): void
    {
        $this->applyShortNameReport($this->getShortNameReport()?->withoutAssignedName());
    }

    public function hasRunBefore(): bool
    {
        return ($this->getRunCount() ?? 0) > 0;
    }

    public function incrementRunCount(): self
    {
        $this->setRunCount(($this->getRunCount() ?? 0) + 1);

        return $this;
    }

    public function resetForReimport(): void
    {
        $this
            ->setStatus(ImportStatus::PENDING)
            ->setRowCount(0)
            ->setRowsPassed(0)
            ->setRowsRejected(0)
            ->setRowsDeduplicated(0)
            ->setRowsDeduplicatedDiscarded(0)
            ->setRowsDeduplicatedReplaced(0)
            ->setRejectFilePath(null)
            ->setRunTime(0);
    }

    public function markAsRunning(): void
    {
        $this->setStatus(ImportStatus::RUNNING);
    }

    public function markAsCompleted(int $total, int $ok, int $rejected, int $runtimeMs): void
    {
        $this
            ->setStatus(ImportStatus::COMPLETED)
            ->setRowCount($total)
            ->setRowsPassed($ok)
            ->setRowsRejected($rejected)
            ->incrementRunCount()
            ->setRunTime($runtimeMs);
    }

    public function markAsPartial(int $total, int $ok, int $rejected, int $runtimeMs): void
    {
        $this
            ->setStatus(ImportStatus::PARTIAL)
            ->setRowCount($total)
            ->setRowsPassed($ok)
            ->setRowsRejected($rejected)
            ->incrementRunCount()
            ->setRunTime($runtimeMs);
    }

    public function markAsFailed(int $runtimeMs, int $total = 0, int $ok = 0, int $rejected = 0): void
    {
        $this
            ->setStatus(ImportStatus::FAILED)
            ->setRowCount($total)
            ->setRowsPassed($ok)
            ->setRowsRejected($rejected)
            ->incrementRunCount()
            ->setRunTime($runtimeMs);
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    #[ORM\PreUpdate]
    public function updateTimestamps(): void
    {
        $this->setUpdatedAt(Clock::get()->now());
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->name ?? 'No name';
    }
}
