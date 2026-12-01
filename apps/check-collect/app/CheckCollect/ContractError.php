<?php

namespace App\CheckCollect;

enum ContractError: string
{
    case Auth = 'E-AUTH';
    case Origin = 'E-ORIGIN';
    case Rate = 'E-RATE';
    case Media = 'E-MEDIA';
    case Range = 'E-RANGE';
    case Scope = 'E-SCOPE';
    case Capability = 'E-CAPABILITY';
    case StaleRevision = 'E-STALE-REVISION';
    case Transition = 'E-TRANSITION';
    case ReviewStale = 'E-REVIEW-STALE';
    case ImageSize = 'E-IMG-SIZE';
    case ImageFormat = 'E-IMG-FORMAT';
    case ImageResolution = 'E-IMG-RESOLUTION';
    case ImageLimit = 'E-IMG-LIMIT';
    case AttachmentRequired = 'E-ATTACHMENT-REQUIRED';
    case Signature = 'E-SIGNATURE';
    case Duplicate = 'E-DUPLICATE';
    case Successor = 'E-SUCCESSOR';
    case BatchFrozen = 'E-BATCH-FROZEN';
    case ReportRevision = 'E-REPORT-REVISION';

    public function status(): int
    {
        return match ($this) {
            self::Auth => 401,
            self::Capability, self::Origin => 403,
            self::Scope => 404,
            self::ImageSize => 413,
            self::ImageFormat, self::Media => 415,
            self::Range => 416,
            self::ImageResolution, self::AttachmentRequired, self::Signature => 422,
            self::ImageLimit, self::Rate => 429,
            default => 409,
        };
    }

    /** @param array<string, mixed>|null $snapshot */
    public function fail(?array $snapshot = null, ?int $retryAfter = null): never
    {
        throw new ContractViolation($this, $snapshot, $retryAfter);
    }
}
