<?php

declare(strict_types=1);

namespace Nvl\Media\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nvl\Media\Conversions\ConversionDefinition;
use Nvl\Media\Enums\MediaAbility;
use Nvl\Media\Enums\MediaLifecycleStatus;
use Nvl\Media\Exceptions\ConversionFailedException;
use Nvl\Media\Models\Media;
use Nvl\Media\Models\MediaImageVariation;
use Nvl\Media\Support\MediaActors;
use Nvl\Media\Support\MediaVariationFileNamer;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Logging\PackageLogger;
use Nvl\Support\Ownership\Contracts\OwnershipBoundary;
use Nvl\Support\Ownership\Contracts\OwnershipWriter;
use Throwable;

/**
 * Complete native MediaVariations operations, including persistence and file effects.
 *
 * @api
 */
final class MediaVariations
{
    public function __construct(
        private readonly MediaAccessService $access,
        private readonly MediaDiskGuard $diskGuard,
        private readonly MediaImageTransformer $imageTransformer,
        private readonly MediaFileEffectScheduler $fileEffects,
        private readonly MediaFileOperator $files,
        private readonly MediaLocalFileMaterializer $materializer,
        private readonly MediaMutationLock $mutationLock,
        private readonly MediaPathResolver $pathResolver,
        private readonly MediaTemporaryFileRegistry $temporaryFiles,
        private readonly PackageLogger $packageLogger,
        private readonly OwnershipWriter $ownershipWriter,
        private readonly OwnershipBoundary $tenantBoundary,
    ) {}

    /**
     * Create the image variation action.
     */

    /**
     * Generate one variation when the media source revision is still current.
     *
     * @return MediaImageVariation|null Null for unsupported media or stale work
     */
    public function generate(Authenticatable|SystemActor $actor,
        Media $media,
        ConversionDefinition $definition,
        ?int $expectedRevision = null,
    ): ?MediaImageVariation {
        $actor = MediaActors::assert($actor);

        return $this->mutationLock->execute(
            $media->id,
            function () use ($actor, $media, $definition, $expectedRevision): ?MediaImageVariation {
                $currentMedia = MediaModelRegistry::query()->find($media->id);

                if (! $currentMedia instanceof Media
                    || ! $currentMedia->isAvailable()
                    || ! $currentMedia->type->supportsConversions()) {
                    return null;
                }

                $sourceRevision = $expectedRevision ?? $currentMedia->revision;

                if ($currentMedia->revision !== $sourceRevision) {
                    $this->generateLogStaleWork($actor, $currentMedia, $definition, $sourceRevision);

                    return null;
                }

                $definition->validate();
                $this->diskGuard->assertAllowed($currentMedia->disk, $currentMedia->visibility);
                $resultExtension = $definition->getResultExtension($currentMedia->extension);
                MediaModelRegistry::newInstance()->getConnection()->transaction(function () use ($actor, &$currentMedia): void {
                    $currentMedia = MediaModelRegistry::query()->lockForUpdate()->findOrFail($currentMedia->id);
                    $this->access->authorize($actor, MediaAbility::Mutate, $currentMedia);
                    $currentMedia->forceFill([
                        'status' => MediaLifecycleStatus::ProcessingVariations,
                        'failure_code' => null,
                        'failure_context' => null,
                    ])->save();
                });

                $temporaryOutput = null;
                $newVariationPath = null;

                try {
                    $temporaryOutputBase = tempnam(sys_get_temp_dir(), 'media_var_');

                    if ($temporaryOutputBase === false) {
                        throw new ConversionFailedException(
                            "Failed to create temporary file for variation [{$definition->name}].",
                        );
                    }

                    $temporaryOutput = $temporaryOutputBase.'.'.$resultExtension;

                    if (! rename($temporaryOutputBase, $temporaryOutput)) {
                        @unlink($temporaryOutputBase);

                        throw new ConversionFailedException(
                            "Failed to prepare temporary output for variation [{$definition->name}].",
                        );
                    }

                    $this->temporaryFiles->track($temporaryOutput);
                    $quality = $definition->targetQuality ?? MediaImageTransformer::DEFAULT_QUALITY;
                    $existing = MediaImageVariation::query()
                        ->where('media_id', $currentMedia->id)
                        ->where('label', $definition->name)
                        ->first();
                    $existingPath = $existing?->getPath();
                    $sourceFile = $this->materializer->lease(
                        $currentMedia->disk,
                        $currentMedia->buildPath(),
                    );

                    try {
                        $result = $this->imageTransformer->process(
                            $sourceFile->path(),
                            $temporaryOutput,
                            $definition,
                        );
                    } finally {
                        $sourceFile->release();
                    }

                    $baseFilename = MediaVariationFileNamer::make(
                        $currentMedia->hash,
                        $definition->name,
                        $result['width'],
                        $result['height'],
                        $resultExtension,
                    );
                    $newFilename = pathinfo($baseFilename, PATHINFO_FILENAME)
                        .'-'.Str::random(16)
                        .'.'.$resultExtension;
                    $newVariationPath = $this->pathResolver->variationPath(
                        $currentMedia,
                        $newFilename,
                    );
                    $contents = file_get_contents($temporaryOutput);

                    if ($contents === false) {
                        throw new ConversionFailedException(
                            "Failed to read processed variation file for [{$definition->name}].",
                        );
                    }

                    if (! $this->files->put(
                        $currentMedia->disk,
                        $newVariationPath,
                        $contents,
                        $currentMedia->visibility,
                    )) {
                        throw new ConversionFailedException(
                            "Failed to store variation [{$definition->name}] on disk [{$currentMedia->disk}].",
                        );
                    }

                    try {
                        $variation = MediaModelRegistry::newInstance()->getConnection()->transaction(function () use (
                            $actor,
                            $currentMedia,
                            $definition,
                            $sourceRevision,
                            $result,
                            $resultExtension,
                            $quality,
                            $existing,
                            $newVariationPath,
                        ): ?MediaImageVariation {
                            $this->fileEffects->deleteAfterRollback(
                                $currentMedia->disk,
                                [$newVariationPath],
                                'variation_new_object',
                            );

                            $lockedMedia = MediaModelRegistry::query()
                                ->lockForUpdate()
                                ->find($currentMedia->id);

                            if (! $lockedMedia instanceof Media
                                || ! $lockedMedia->isAvailable()
                                || $lockedMedia->revision !== $sourceRevision) {
                                return null;
                            }
                            $this->access->authorize($actor, MediaAbility::Mutate, $lockedMedia);

                            $variation = MediaImageVariation::query()->firstOrNew([
                                'media_id' => $lockedMedia->id,
                                'label' => $definition->name,
                            ]);
                            if (! $variation->exists) {
                                $variation->forceFill($this->tenantBoundary->attributes('media.variations'));
                            }
                            $variation->forceFill([
                                'storage_path' => $newVariationPath,
                                'width' => $result['width'],
                                'height' => $result['height'],
                                'size' => $result['size'],
                                'format' => $resultExtension,
                                'quality' => $quality,
                                'status' => MediaLifecycleStatus::Available->value,
                                'source_revision' => $sourceRevision,
                                'attempts' => $existing instanceof MediaImageVariation
                                    ? $existing->attempts + 1
                                    : 1,
                                'failure_context' => null,
                            ]);
                            if ($variation->exists) {
                                $variation->save();
                            } else {
                                $this->ownershipWriter->create(MediaImageVariation::class, static function (array $attributes) use ($variation): MediaImageVariation {
                                    $variation->forceFill($attributes)->save();

                                    return $variation;
                                });
                            }

                            $lockedMedia->forceFill([
                                'status' => MediaLifecycleStatus::Available,
                            ])->save();

                            return $variation;
                        });
                    } catch (Throwable $exception) {
                        $this->fileEffects->deleteNow(
                            $currentMedia->disk,
                            [$newVariationPath],
                            'variation_pre_commit_failure',
                        );
                        if ($exception instanceof AuthorizationException) {
                            throw $exception;
                        }

                        throw new ConversionFailedException(
                            "DB commit failed for variation [{$definition->name}] on media [{$currentMedia->id}]: {$exception->getMessage()}",
                            previous: $exception,
                        );
                    }

                    if (! $variation instanceof MediaImageVariation) {
                        $this->fileEffects->deleteNow(
                            $currentMedia->disk,
                            [$newVariationPath],
                            'variation_stale_object',
                        );
                        $this->generateLogStaleWork($actor, $currentMedia, $definition, $sourceRevision);

                        return null;
                    }

                    if (is_string($existingPath) && $existingPath !== $newVariationPath) {
                        $this->fileEffects->deleteAfterCommit(
                            $currentMedia->disk,
                            [$existingPath],
                            'variation_superseded_object',
                        );
                    }

                    return $variation;
                } catch (AuthorizationException $exception) {
                    $this->generateRecordFailure($actor, $currentMedia, $definition, new ConversionFailedException(
                        "Variation [{$definition->name}] was not authorized for media [{$currentMedia->id}].",
                        previous: $exception,
                    ));

                    throw $exception;
                } catch (ConversionFailedException $exception) {
                    $this->generateRecordFailure($actor, $currentMedia, $definition, $exception);

                    throw $exception;
                } catch (Throwable $exception) {
                    if (is_string($newVariationPath)) {
                        $this->fileEffects->deleteNow(
                            $currentMedia->disk,
                            [$newVariationPath],
                            'variation_unexpected_failure',
                        );
                    }

                    $failure = new ConversionFailedException(
                        "Variation [{$definition->name}] failed for media [{$currentMedia->id}]: {$exception->getMessage()}",
                        previous: $exception,
                    );
                    $this->generateRecordFailure($actor, $currentMedia, $definition, $failure);

                    throw $failure;
                } finally {
                    if (is_string($temporaryOutput)) {
                        $this->temporaryFiles->release($temporaryOutput);
                    }
                }
            },
        );
    }

    /**
     * Persist bounded failure diagnostics while keeping the verified source usable.
     */
    private function generateRecordFailure(Authenticatable|SystemActor $actor,
        Media $media,
        ConversionDefinition $definition,
        ConversionFailedException $exception,
    ): void {
        $context = [
            'variation' => $definition->name,
            'exception' => $exception::class,
            'message' => mb_substr($exception->getMessage(), 0, 1000),
        ];

        MediaModelRegistry::newInstance()->getConnection()->transaction(function () use ($media, $definition, $context): void {
            MediaModelRegistry::query()
                ->whereKey($media->id)
                ->where('status', MediaLifecycleStatus::ProcessingVariations->value)
                ->update([
                    'status' => MediaLifecycleStatus::Available,
                    'failure_code' => 'variation_failed',
                    'failure_context' => json_encode($context, JSON_THROW_ON_ERROR),
                ]);

            $variations = MediaImageVariation::query()
                ->where('media_id', $media->id)
                ->where('label', $definition->name);
            (clone $variations)->update([
                'failure_context' => json_encode($context, JSON_THROW_ON_ERROR),
                'attempts' => DB::raw('attempts + 1'),
            ]);
            // A variation already generated from this source revision still has its object: it stays deliverable.
            $variations
                ->where(function (Builder $stale) use ($media): void {
                    $stale->where('status', '!=', MediaLifecycleStatus::Available->value)
                        ->orWhere('source_revision', '!=', $media->revision);
                })
                ->update(['status' => MediaLifecycleStatus::Failed->value]);
        });
    }

    /**
     * Record a stale variation attempt as an expected concurrency outcome.
     */
    private function generateLogStaleWork(Authenticatable|SystemActor $actor,
        Media $media,
        ConversionDefinition $definition,
        int $expectedRevision,
    ): void {
        $this->packageLogger->log('media', 'info', 'nvl.media.variation_work.stale', [
            'media_id' => $media->id,
            'variation' => $definition->name,
            'expected_revision' => $expectedRevision,
            'current_revision' => $media->revision,
        ], 'normal');
    }
}
