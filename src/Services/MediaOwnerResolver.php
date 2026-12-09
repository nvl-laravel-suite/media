<?php

declare(strict_types=1);

namespace Nvl\Media\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use InvalidArgumentException;

/**
 * Reloads persisted polymorphic Media host records so authorization and mutations observe canonical storage state.
 *
 * @internal
 */
final readonly class MediaOwnerResolver
{
    /**
     * Reload the owner from its canonical model storage. `$withTrashed` also admits a soft-deleted owner,
     * for example a comment being force-deleted, while every other global scope still applies.
     *
     * @template TModel of Model
     *
     * @param  TModel  $owner
     * @return TModel
     */
    public function resolve(Model $owner, bool $lock = false, bool $withTrashed = false): Model
    {
        $class = $owner::class;
        $prototype = new $class;
        $key = $owner->getKey();

        if (! $owner->exists
            || (! is_int($key) && ! is_string($key))
            || $key === ''
            || $owner->getTable() !== $prototype->getTable()
            || $owner->getKeyName() !== $prototype->getKeyName()
            || ($owner->getConnectionName() !== null && $owner->getConnectionName() !== $prototype->getConnection()->getName())
            || $owner->getConnection() !== $prototype->getConnection()
            || $owner->getRawOriginal($owner->getKeyName()) !== $key) {
            throw new InvalidArgumentException('A Media host must retain its persisted canonical identity.');
        }

        $query = $prototype->newQuery()->useWritePdo()->whereKey($key);

        if ($withTrashed) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $resolved = $query->first();

        if (! $resolved instanceof $class) {
            throw (new ModelNotFoundException)->setModel($class, [$key]);
        }

        return $resolved;
    }
}
