<?php

declare(strict_types=1);

namespace App\Import\Domain\Enum;

/**
 * Stable reason codes for runs that ended as failed. Never store exception messages instead.
 */
enum ImportRunReasonCode: string
{
    case MissingCreator = 'missing_creator';
    case MissingHospital = 'missing_hospital';
    case MissingImportPermission = 'missing_import_permission';
    /** Legacy (#1350): no longer produced since closure imports left the beta; kept for stored runs. */
    case MissingClosureRole = 'missing_closure_role';
    case TypeMismatch = 'type_mismatch';
    case MissingFilePath = 'missing_file_path';
    case InvalidFilePath = 'invalid_file_path';
    case FileNotFound = 'file_not_found';
    /** The source file has a layout the importer does not understand (#1005); checked before any row is mapped. */
    case FormatUnsupported = 'format_unsupported';
    case InvalidFile = 'invalid_file';
    case NoRows = 'no_rows';
    case RejectionRatioExceeded = 'rejection_ratio_exceeded';
    case ProcessingError = 'processing_error';
    case RetriesExhausted = 'retries_exhausted';
    /** Encounter import: the hospital's pseudonym key generation changed after the upload (ADR 027). */
    case KeyGenerationChanged = 'key_generation_changed';

    /**
     * The run stopped at a precondition, before it removed the rows of an earlier run.
     */
    public function endsBeforeProcessing(): bool
    {
        return match ($this) {
            self::MissingCreator,
            self::MissingHospital,
            self::MissingImportPermission,
            self::MissingClosureRole,
            self::TypeMismatch,
            self::MissingFilePath,
            self::InvalidFilePath,
            self::FileNotFound,
            self::FormatUnsupported => true,
            default => false,
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::MissingCreator => 'Import has no creator user',
            self::MissingHospital => 'Import has no hospital',
            self::MissingImportPermission => 'No current import permission for the hospital',
            self::MissingClosureRole => 'Creator had no closure beta role (legacy)',
            self::TypeMismatch => 'Import type does not match the processing workflow',
            self::MissingFilePath => 'Import has no file path',
            self::InvalidFilePath => 'Invalid import file path',
            self::FileNotFound => 'Import source file was not found',
            self::FormatUnsupported => 'Import file has an unsupported layout',
            self::InvalidFile => 'Import file failed validation',
            self::NoRows => 'Import file contained no rows',
            self::RejectionRatioExceeded => 'Import exceeded the maximum allowed rejection ratio',
            self::ProcessingError => 'Import processing failed',
            self::RetriesExhausted => 'Import processing failed repeatedly and was given up',
            self::KeyGenerationChanged => 'The pseudonym key generation of the hospital changed after the upload',
        };
    }
}
