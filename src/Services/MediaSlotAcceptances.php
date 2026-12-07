<?php

declare(strict_types=1);

namespace Nvl\Media\Services;

use Closure;
use Nvl\Media\Models\Media;
use Nvl\Media\Slots\MediaSlot;
use WeakMap;

/**
 * Remembers, for the current request or job, which uploads a slot's custom file acceptor accepted.
 *
 * `MediaUploader::upload()` runs the slot's `acceptsFile()` callback on the submitted file and records the stored
 * Media here, so a following slot-aware `MediaAttachments::attach()` with the same slot definition admits that
 * record while its bytes are unchanged. Entries are keyed by the acceptor closure itself: another slot definition,
 * a later registration or another scope proves nothing.
 *
 * @internal
 */
final class MediaSlotAcceptances
{
    /** @var WeakMap<Closure, array<string, string>> Media digests keyed by Media id, per acceptor */
    private WeakMap $accepted;

    public function __construct()
    {
        $this->accepted = new WeakMap;
    }

    /**
     * Record that the slot's acceptor accepted the file stored as this Media record.
     */
    public function record(MediaSlot $slot, Media $media): void
    {
        $acceptor = $slot->fileAcceptor;

        if ($acceptor === null) {
            return;
        }

        $accepted = $this->accepted[$acceptor] ?? [];
        $accepted[$media->id] = $media->digest;
        $this->accepted[$acceptor] = $accepted;
    }

    /**
     * Whether the slot's acceptor accepted this Media record with its current bytes.
     */
    public function accepted(MediaSlot $slot, Media $media): bool
    {
        $acceptor = $slot->fileAcceptor;

        if ($acceptor === null) {
            return false;
        }

        $digest = ($this->accepted[$acceptor] ?? [])[$media->id] ?? null;

        return is_string($digest) && hash_equals($digest, $media->digest);
    }
}
