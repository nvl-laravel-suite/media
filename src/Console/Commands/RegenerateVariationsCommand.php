<?php

declare(strict_types=1);

namespace Nvl\Media\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Nvl\Media\Enums\MediaType;
use Nvl\Media\Jobs\RegenerateMediaVariationsJob;
use Nvl\Media\Models\Media;
use Nvl\Media\Services\MediaModelRegistry;
use Nvl\Media\Services\MediaVariationDispatcher;
use Nvl\Media\Services\MediaVariations;
use Nvl\Media\Support\MediaQueueEnvelope;
use Nvl\Support\Enums\SystemActor;
use Throwable;

/**
 * Artisan command for batch-regenerating image variations across media records.
 *
 * Supports filtering by type, disk, variation label, and date range. Both paths resolve each record's
 * definitions as upload and replacement do. Can run synchronously for small batches or dispatch to the
 * queue for large catalogs.
 */
class RegenerateVariationsCommand extends Command
{
    /** @var string */
    protected $signature = 'nvl:media:regenerate
        {--type=image : Media type filter (image, video, etc.)}
        {--disk= : Storage disk filter}
        {--preset=* : Variation labels to regenerate (default: every definition each media resolves)}
        {--after= : Only process media created after this date (Y-m-d)}
        {--before= : Only process media created before this date (Y-m-d)}
        {--dry-run : Show what would be processed without acting}
        {--sync : Process inline instead of dispatching to queue}
        {--force : Skip confirmation prompt}';

    /** @var string */
    protected $description = 'Regenerate image variations for media records matching the given filters.';

    public function __construct(
        private readonly MediaVariations $generateVariationAction,
        private readonly MediaVariationDispatcher $variationDispatcher,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int Exit code
     */
    public function handle(): int
    {
        return $this->handleBounded();
    }

    /** Execute regeneration inside an already-established ownership boundary. */
    private function handleBounded(): int
    {
        $type = $this->resolveType();
        $disk = $this->option('disk');
        $presetNames = $this->resolvePresets();
        $after = $this->option('after');
        $before = $this->option('before');

        $count = $this->countAffected($type, is_string($disk) ? $disk : null, is_string($after) ? $after : null, is_string($before) ? $before : null);

        $presetLabel = empty($presetNames) ? 'all enabled presets' : implode(', ', $presetNames);
        $this->info("Found {$count} media records matching filters.");
        $this->info("Presets: {$presetLabel}");

        if ($count === 0) {
            $this->warn('No media records to process.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info('[dry-run] Would regenerate variations for '.$count.' media records.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Regenerate variations for {$count} media records?")) {
            $this->info('Cancelled.');

            return self::SUCCESS;
        }

        if ($this->option('sync')) {
            return $this->processSync($type, is_string($disk) ? $disk : null, $presetNames, is_string($after) ? $after : null, is_string($before) ? $before : null);
        }

        return $this->processQueued($type, is_string($disk) ? $disk : null, $presetNames, is_string($after) ? $after : null, is_string($before) ? $before : null);
    }

    /**
     * Process regeneration synchronously for small batches.
     *
     * Each media record regenerates the same definitions the queued path dispatches for it.
     *
     * @param  MediaType|null  $type  Media type filter
     * @param  string|null  $disk  Disk filter
     * @param  list<string>  $presetNames  Variation label filters (empty = every definition the media resolves)
     * @param  string|null  $after  Created-after filter
     * @param  string|null  $before  Created-before filter
     */
    private function processSync(?MediaType $type, ?string $disk, array $presetNames, ?string $after, ?string $before): int
    {
        $labels = $presetNames === [] ? null : $presetNames;
        $query = $this->buildQuery($type, $disk, $after, $before);
        $processed = 0;
        $errors = 0;

        $bar = $this->output->createProgressBar($query->count());
        $bar->start();

        $query->with('associations.associable')->chunkById(100, function ($chunk) use ($labels, &$processed, &$errors, $bar): void {
            foreach ($chunk as $media) {
                /** @var Media $media */
                $definitions = $this->variationDispatcher->regenerationDefinitions($media, $labels);

                if ($definitions === []) {
                    $bar->advance();

                    continue;
                }

                foreach ($definitions as $definition) {
                    try {
                        $this->generateVariationAction->generate(SystemActor::Background, $media, $definition);
                    } catch (Throwable $e) {
                        $errors++;
                        $this->newLine();
                        $this->warn("  Failed [{$definition->name}] for media [{$media->id}]: {$e->getMessage()}");
                    }
                }

                $processed++;
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        if ($processed === 0) {
            $this->error('No valid presets found for the matching media.');

            return self::FAILURE;
        }

        $this->info("Processed {$processed} media records. Errors: {$errors}.");

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Dispatch regeneration to the queue for large batches.
     *
     * @param  MediaType|null  $type  Media type filter
     * @param  string|null  $disk  Disk filter
     * @param  list<string>  $presetNames  Preset filters
     * @param  string|null  $after  Created-after filter
     * @param  string|null  $before  Created-before filter
     */
    private function processQueued(?MediaType $type, ?string $disk, array $presetNames, ?string $after, ?string $before): int
    {
        $job = new RegenerateMediaVariationsJob(
            type: $type,
            disk: $disk,
            createdAfter: $after,
            createdBefore: $before,
            presetNames: ! empty($presetNames) ? $presetNames : null,
            envelope: MediaQueueEnvelope::ownership(),
        );

        Bus::dispatch($job);

        $this->info('Regeneration job dispatched to queue.');

        return self::SUCCESS;
    }

    /**
     * Resolve the media type from the --type option.
     */
    private function resolveType(): MediaType
    {
        $typeValue = $this->option('type');

        if (! is_string($typeValue)) {
            return MediaType::IMAGE;
        }

        return MediaType::tryFrom($typeValue) ?? MediaType::IMAGE;
    }

    /**
     * Resolve preset names from the --preset option.
     *
     * @return list<string>
     */
    private function resolvePresets(): array
    {
        return $this->normalizePresetOption($this->option('preset'));
    }

    /**
     * Normalize Laravel's cross-version command option return type.
     *
     * @return list<string>
     */
    private function normalizePresetOption(mixed $presets): array
    {
        if (! is_array($presets)) {
            return [];
        }

        return array_values(array_filter($presets, static fn (mixed $v): bool => is_string($v) && $v !== ''));
    }

    /**
     * Count matching media records for the given filters.
     *
     * @param  MediaType|null  $type  Media type filter
     * @param  string|null  $disk  Disk filter
     * @param  string|null  $after  Created-after filter
     * @param  string|null  $before  Created-before filter
     */
    private function countAffected(?MediaType $type, ?string $disk, ?string $after, ?string $before): int
    {
        return $this->buildQuery($type, $disk, $after, $before)->count();
    }

    /**
     * Build the filtered query for matching media records.
     *
     * @param  MediaType|null  $type  Media type filter
     * @param  string|null  $disk  Disk filter
     * @param  string|null  $after  Created-after filter
     * @param  string|null  $before  Created-before filter
     * @return Builder<Media>
     */
    private function buildQuery(?MediaType $type, ?string $disk, ?string $after, ?string $before): Builder
    {
        $query = MediaModelRegistry::query()->available();

        if ($type !== null) {
            $query->where('type', $type->value);
        } else {
            $query->where('type', MediaType::IMAGE->value);
        }

        if ($disk !== null) {
            $query->where('disk', $disk);
        }

        if ($after !== null) {
            $query->where('created_at', '>=', Carbon::parse($after)->startOfDay());
        }

        if ($before !== null) {
            $query->where('created_at', '<=', Carbon::parse($before)->endOfDay());
        }

        return $query->orderBy('id');
    }
}
