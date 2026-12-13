<?php

declare(strict_types=1);

namespace Nvl\Media\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Nvl\Media\Models\MediaAssociation;
use Nvl\Support\Owners\OwnerIdentifier;
use Nvl\Support\Relations\TextColumnComparison;

/**
 * Opt-in lifecycle hook that detaches an owner's media associations on permanent owner deletion.
 *
 * Soft-deleted owners retain their media associations until permanently force-deleted.
 * Underlying media assets remain intact in the media library.
 *
 * @api
 */
trait DeletesMediaAssociationsOnOwnerDelete
{
    protected static function bootDeletesMediaAssociationsOnOwnerDelete(): void
    {
        $cleanup = static function (Model $owner): void {
            $ownerId = OwnerIdentifier::normalize($owner->getKey(), 'Media owner');
            if ($ownerId === null) {
                return;
            }

            $morphType = $owner->getMorphClass();

            while (true) {
                $query = MediaAssociation::query();
                TextColumnComparison::whereExact($query, 'associable_type', $morphType);
                TextColumnComparison::whereExact($query, 'associable_id', $ownerId);

                $ids = $query
                    ->orderBy('id')
                    ->limit(100)
                    ->pluck('id')
                    ->filter(static fn (mixed $id): bool => is_string($id))
                    ->values()
                    ->all();

                if ($ids === []) {
                    break;
                }

                MediaAssociation::query()->whereIn('id', $ids)->delete();
            }
        };

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::registerModelEvent('forceDeleted', $cleanup);
        } else {
            static::deleted($cleanup);
        }
    }
}
