<?php

declare(strict_types=1);

namespace Nvl\Media\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;
use Nvl\Media\Contracts\HasNvlMedia;
use Nvl\Media\Exceptions\MediaBatchReadException;
use Nvl\Media\Relations\ExactMediaText;
use Nvl\Media\Services\MediaModelRegistry;
use Nvl\Support\Owners\OwnerBatch;
use Nvl\Support\Owners\OwnerIdentity;

/** Reloads exact captured identities through canonical host scopes. */
final readonly class MediaBatchOwnerAdmission
{
    /** Canonically reload each concrete owner class once. */
    public function admit(OwnerBatch $input): OwnerBatch
    {
        $groups = [];
        foreach ($input->identities() as $index => $identity) {
            $this->assertPrototype($input->owners()[$index]);
            $groups[$identity->model][] = $identity->id;
        }
        $loaded = [];
        foreach ($groups as $class => $ids) {
            $prototype = new $class;
            $query = $this->scope($prototype->newQuery()->withoutEagerLoads());
            $query->where(function (Builder $keys) use ($prototype, $ids): void {
                foreach ($ids as $id) {
                    $keys->orWhere(fn (Builder $key) => self::exact($key, $prototype->getQualifiedKeyName(), $id));
                }
            });
            foreach ($query->get() as $owner) {
                $identity = OwnerIdentity::fromModel($owner);
                $loaded[$identity->type][$identity->id] = $owner;
            }
        }
        $canonical = [];
        foreach ($input->identities() as $identity) {
            $canonical[] = $loaded[$identity->type][$identity->id]
                ?? throw (new ModelNotFoundException)->setModel($identity->model, [$identity->id]);
        }

        return OwnerBatch::fromModels($canonical);
    }

    /** Reject capability, declared connection and table drift before package SQL. */
    public function assertPrototype(Model $owner): void
    {
        $prototype = new ($owner::class);
        $media = MediaModelRegistry::newInstance();
        if (! $owner instanceof HasNvlMedia) {
            throw new InvalidArgumentException('Media batch owners must implement HasNvlMedia.');
        }
        if (($prototype->getConnectionName() !== null && $owner->getConnectionName() !== $prototype->getConnectionName())
            || ($owner->getConnectionName() !== null && $owner->getConnectionName() !== $prototype->getConnection()->getName())
            || $owner->getTable() !== $prototype->getTable()
            || $owner->getConnection() !== $media->getConnection()
            || $prototype->getConnection() !== $media->getConnection()) {
            throw new MediaBatchReadException('Media owners must retain their canonical table and package connection.');
        }
    }

    /** Apply mandatory soft-delete protection around retained host scopes.
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    public function scope(Builder $query): Builder
    {
        $this->groupCallerPredicates($query);
        $owner = $query->getModel();
        if (in_array(SoftDeletes::class, class_uses_recursive($owner), true) && method_exists($owner, 'getQualifiedDeletedAtColumn')) {
            $column = $owner->getQualifiedDeletedAtColumn();
            if (! is_string($column)) {
                throw new MediaBatchReadException('A canonical Media owner requires a valid soft-delete column.');
            }
            $query->whereNull($column);
        }

        return $query;
    }

    /** Keep caller OR clauses inside each mandatory owner guard without changing other query state.
     * @template T of Model
     *
     * @param  Builder<T>  $query
     */
    private function groupCallerPredicates(Builder $query): void
    {
        $base = $query->getQuery();
        if ($base->wheres === []) {
            return;
        }
        $nested = $base->forNestedWhere();
        $nested->wheres = $base->wheres;
        $nested->setBindings($base->getRawBindings()['where'], 'where');
        $base->wheres = [];
        $base->setBindings([], 'where');
        $base->addNestedWhereQuery($nested);
    }

    /** Compare exact textual identities with bound values.
     * @template T of Model
     *
     * @param  Builder<T>  $query
     */
    public static function exact(Builder $query, string $column, string $value): void
    {
        $connection = $query->getModel()->getConnection();
        $wrapped = ExactMediaText::text($connection->getQueryGrammar()->wrap($column));
        $query->whereRaw(ExactMediaText::value($wrapped, $connection->getDriverName()), [$value, $value]);
    }
}
