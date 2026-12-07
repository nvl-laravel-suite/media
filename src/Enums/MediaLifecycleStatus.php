<?php

declare(strict_types=1);

namespace Nvl\Media\Enums;

/**
 * Persisted lifecycle state for a media binary.
 *
 * Native operations assign Available, ProcessingVariations, PendingScan and Quarantined to Media rows. Deletion is
 * a soft delete that keeps the current status; check `trashed()` instead.
 *
 * @api
 */
enum MediaLifecycleStatus: string
{
    /** Never assigned natively; only adopted from a legacy row by `MediaImport`. */
    case PendingUpload = 'pending_upload';

    /** A completed multipart upload awaiting `MediaScan::finalize()`. */
    case PendingScan = 'pending_scan';

    /** A scan result that was not clean or did not match the stored bytes. */
    case Quarantined = 'quarantined';

    /** A verified, usable binary. */
    case Available = 'available';

    /** Usable while a variation is being generated. */
    case ProcessingVariations = 'processing_variations';

    /** Marks a failed `MediaImageVariation`; on Media rows only adopted from a legacy row by `MediaImport`. */
    case Failed = 'failed';

    /** Never assigned natively; only adopted from a legacy row by `MediaImport`. */
    case Deleted = 'deleted';

    /**
     * Determine whether the binary may be associated or delivered.
     */
    public function isUsable(): bool
    {
        return in_array($this, [self::Available, self::ProcessingVariations], true);
    }
}
