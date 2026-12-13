<?php

declare(strict_types=1);

namespace Nvl\Media\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Nvl\Media\Database\Factories\MediaAssociationFactory;
use Nvl\Media\Definitions\Tables\MediaTables;
use Nvl\Media\Services\MediaModelRegistry;
use Nvl\Support\Config\PackageStorage;
use Nvl\Support\Relations\StringBelongsTo;
use Nvl\Support\Relations\StringMorphTo;

/**
 * MediaAssociation: polymorphic pivot linking media to any associable model.
 *
 * @property string $id
 * @property string $media_id
 * @property string $associable_type
 * @property string $associable_id
 * @property string $collection
 * @property string|null $locale
 * @property int $order
 * @property bool $is_active True on every natively created row; native operations delete rows instead of deactivating them.
 * @property Carbon|null $replaced_at Never set by native operations; retained for adopted legacy rows.
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @api
 */
class MediaAssociation extends Model
{
    /** @use HasFactory<MediaAssociationFactory> */
    use HasFactory;

    use HasUuids;

    public const string TABLE = MediaTables::Associations;

    protected $table = self::TABLE;

    /** @var list<string> */
    protected $fillable = [
        'media_id',
        'associable_type',
        'associable_id',
        'collection',
        'locale',
        'order',
        'is_active',
        'replaced_at',
        'metadata',
    ];

    /**
     * Model attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order' => 'integer',
            'is_active' => 'boolean',
            'replaced_at' => 'datetime',
            'metadata' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /* ---------------------------------------------------------------
     * Relationships
     * ------------------------------------------------------------- */

    /**
     * The media record this association points to.
     *
     * @return BelongsTo<Media, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(MediaModelRegistry::modelClass(), 'media_id');
    }

    /**
     * The polymorphic model this media is associated with.
     *
     * @return MorphTo<Model, $this>
     */
    public function associable(): MorphTo
    {
        return StringMorphTo::forModel($this, 'associable_id', 'associable_type', 'associable');
    }

    /**
     * Use StringBelongsTo for varchar associable_id lookups so whereHasMorph('associable', ...) works on PostgreSQL UUID owners.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $child
     * @param  string  $foreignKey
     * @param  string  $ownerKey
     * @param  string  $relation
     * @return BelongsTo<TRelatedModel, TDeclaringModel>
     */
    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation)
    {
        if ($foreignKey === 'associable_id') {
            return new StringBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    /* ---------------------------------------------------------------
     * Scopes
     * ------------------------------------------------------------- */

    /**
     * Scope to a specific collection name.
     *
     * @param  Builder<static>  $query
     */
    public function scopeForCollection(Builder $query, string $collection): void
    {
        $query->where('collection', $collection);
    }

    /**
     * Scope to associations for a specific model instance.
     *
     * @param  Builder<static>  $query
     */
    public function scopeForModel(Builder $query, Model $model): void
    {
        $key = $model->getKey();

        $query->where('associable_type', $model->getMorphClass())
            ->where('associable_id', is_int($key) || is_string($key) ? (string) $key : $key);
    }

    /**
     * Scope to order by the order column, then by identifier so equal positions keep creation order.
     *
     * @param  Builder<static>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('order')->orderBy($this->qualifyColumn('id'));
    }

    /** Resolve the configured package storage table. */
    public function getTable(): string
    {
        return MediaTables::get(MediaTables::Associations);
    }

    /** Resolve the package connection through shared infrastructure defaults. */
    public function getConnectionName(): ?string
    {
        return PackageStorage::connectionName($this->connection ?? PackageStorage::connection('media') ?? parent::getConnectionName());
    }

    /**
     * Return the package's runtime fixture factory.
     *
     * @return Factory<MediaAssociation>
     *
     * @internal
     */
    protected static function newFactory(): Factory
    {
        return MediaAssociationFactory::new();
    }
}
