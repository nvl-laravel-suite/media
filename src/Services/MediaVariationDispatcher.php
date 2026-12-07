<?php

declare(strict_types=1);

namespace Nvl\Media\Services;

use Illuminate\Database\Eloquent\Model;
use Nvl\Media\Contracts\HasNvlMedia;
use Nvl\Media\Conversions\ConversionDefinition;
use Nvl\Media\Jobs\GenerateImageVariationJob;
use Nvl\Media\MediaRegistration;
use Nvl\Media\Models\Media;
use Nvl\Media\Slots\MediaSlot;
use Nvl\Media\Support\MediaImageConfiguration;
use Nvl\Media\Support\MediaQueueConfiguration;
use Nvl\Media\Support\MediaQueueEnvelope;
use Nvl\Support\Logging\PackageLogger;
use Nvl\Support\Ownership\ValueObjects\OwnershipJobEnvelope;
use Throwable;

/**
 * MediaVariationDispatcher resolves and dispatches variation definitions for existing media records.
 *
 * @internal
 */
final class MediaVariationDispatcher
{
    public function __construct(
        private readonly MediaConfiguredVariationService $configuredVariationService,
        private readonly MediaFileEffectScheduler $fileEffects,
        private readonly MediaVariationDefinitionNormalizer $definitionNormalizer,
        private PackageLogger $packageLogger,
    ) {}

    /**
     * Dispatch globally configured variations for a freshly uploaded media record.
     *
     * @param  Media  $media  Uploaded media record
     */
    public function dispatchConfiguredForUpload(Media $media): void
    {
        $definitions = array_replace(
            $this->collectConfiguredDefinitions($media),
            $this->collectUploadDefinitions($media),
        );

        $this->dispatchDefinitions($media, $definitions);
    }

    /**
     * Dispatch only missing global and upload-specific definitions for reused media.
     */
    public function dispatchMissingConfiguredForUpload(Media $media): void
    {
        $definitions = array_replace(
            $this->collectConfiguredDefinitions($media),
            $this->collectUploadDefinitions($media),
        );

        $this->dispatchDefinitions($media, $definitions, true);
    }

    /**
     * Dispatch only the variations that are missing for a specific associable collection.
     */
    public function dispatchMissingForAssociation(Media $media, Model&HasNvlMedia $model, string $slotName): void
    {
        $definitions = array_replace(
            $this->collectConfiguredDefinitions($media),
            $this->collectDefinitionsForAssociation($media, $model, $slotName),
            $this->collectUploadDefinitions($media),
        );

        $this->dispatchDefinitions($media, $definitions, true);
    }

    /**
     * Regenerate all configured variations for the media's current state and associations.
     */
    public function dispatchForCurrentState(Media $media): void
    {
        if (! $media->type->supportsConversions()) {
            return;
        }

        $this->dispatchDefinitions($media, $this->currentStateDefinitions($media, $this->collectConfiguredDefinitions($media)));
    }

    /**
     * Resolve the definitions regeneration reproduces for a media record's current state.
     *
     * Precedence matches upload and replacement: global presets and the `optimized` output conversion, then the
     * slot and model conversions of each association, then the definitions persisted with the upload. Without
     * labels every enabled global preset is included; with labels only those labels are kept, and a named global
     * preset is included even when disabled in configuration. Media the configured image driver cannot decode,
     * and disabled slot, model or upload definitions, yield nothing.
     *
     * @param  list<string>|null  $labels
     * @return array<string, ConversionDefinition>
     */
    public function regenerationDefinitions(Media $media, ?array $labels = null): array
    {
        if (! $media->type->supportsConversions() || ! MediaImageConfiguration::driverDecodes($media->extension)) {
            return [];
        }

        $definitions = $this->currentStateDefinitions($media, $this->configuredVariationService->configuredDefinitionsFor(
            media: $media,
            presetNames: $labels,
            enabledOnly: $labels === null,
        ));

        if ($labels !== null) {
            $definitions = array_intersect_key($definitions, array_flip($labels));
        }

        return array_filter(
            $definitions,
            static fn (ConversionDefinition $definition): bool => $definition->enabled,
        );
    }

    /**
     * Layer each association's slot and model conversions, then the persisted upload definitions, over the given ones.
     *
     * @param  array<string, ConversionDefinition>  $definitions
     * @return array<string, ConversionDefinition>
     */
    private function currentStateDefinitions(Media $media, array $definitions): array
    {
        $media->loadMissing('associations.associable');

        foreach ($media->associations as $association) {
            $associable = $association->associable;

            if (! $associable instanceof HasNvlMedia) {
                continue;
            }

            $slotName = data_get($association->metadata, 'slot');
            $resolvedSlotName = is_string($slotName) && $slotName !== ''
                ? $slotName
                : $association->collection;

            foreach ($this->collectDefinitionsForAssociation($media, $associable, $resolvedSlotName) as $name => $definition) {
                $definitions[$name] = $definition;
            }
        }

        return array_replace($definitions, $this->collectUploadDefinitions($media));
    }

    /**
     * Collect slot-level and model-level conversion definitions for one association.
     *
     * @return array<string, ConversionDefinition>
     */
    public function collectDefinitionsForAssociation(Media $media, Model&HasNvlMedia $model, string $slotName): array
    {
        /** @var array<string, ConversionDefinition> $definitions */
        $definitions = [];

        $slotConfig = MediaRegistration::forOwner($model)->getSlot($slotName);

        if ($slotConfig instanceof MediaSlot) {
            foreach ($slotConfig->getConversionDefinitions() as $name => $definition) {
                $definitions[$name] = $definition;
            }
        }

        foreach (MediaRegistration::forOwner($model, $media)->conversions() as $conversion) {
            if ($conversion->shouldBePerformedOn($slotName)) {
                $definitions[$conversion->name] = $conversion;
            }
        }

        return $definitions;
    }

    /**
     * Collect globally configured variation definitions for this media.
     *
     * @return array<string, ConversionDefinition>
     */
    private function collectConfiguredDefinitions(Media $media): array
    {
        return $this->configuredVariationService->configuredDefinitionsFor(
            media: $media,
            includePresets: (bool) config('nvl-media.auto_generate_variations', true),
        );
    }

    /**
     * Resolve definitions persisted specifically for this upload.
     *
     * @return array<string, ConversionDefinition>
     */
    private function collectUploadDefinitions(Media $media): array
    {
        return $this->definitionNormalizer->definitions($media->variation_definitions);
    }

    /**
     * Dispatch variation generation for the provided definitions.
     *
     * @param  array<string, ConversionDefinition>  $definitions
     */
    private function dispatchDefinitions(Media $media, array $definitions, bool $missingOnly = false): void
    {
        $envelope = MediaQueueEnvelope::ownership();
        $this->fileEffects->afterCommit(function () use ($media, $definitions, $missingOnly, $envelope): void {
            $this->dispatchDefinitionsNow($media, $definitions, $missingOnly, $envelope);
        });
    }

    /**
     * Dispatch already-committed variation definitions.
     *
     * @param  array<string, ConversionDefinition>  $definitions
     */
    private function dispatchDefinitionsNow(
        Media $media,
        array $definitions,
        bool $missingOnly = false,
        ?OwnershipJobEnvelope $envelope = null,
    ): void {
        if (! $media->isAvailable()
            || ! $media->type->supportsConversions()
            || ! MediaImageConfiguration::driverDecodes($media->extension)
            || empty($definitions)) {
            return;
        }

        if ($missingOnly) {
            $media->loadMissing('imageVariations');
            $existingLabels = $media->imageVariations->pluck('label')->all();

            $definitions = array_filter(
                $definitions,
                static fn (ConversionDefinition $definition): bool => $definition->enabled && ! in_array($definition->name, $existingLabels, true),
            );
        } else {
            $definitions = array_filter(
                $definitions,
                static fn (ConversionDefinition $definition): bool => $definition->enabled,
            );
        }

        if (empty($definitions)) {
            return;
        }

        $shouldQueue = MediaQueueConfiguration::enabled();

        foreach ($definitions as $definition) {
            try {
                if ($shouldQueue && $definition->shouldBeQueued) {
                    GenerateImageVariationJob::dispatch(
                        $media->id,
                        $definition->name,
                        $definition,
                        $media->revision,
                        $envelope,
                    )->afterCommit();

                    continue;
                }

                app()->call([new GenerateImageVariationJob(
                    $media->id,
                    $definition->name,
                    $definition,
                    $media->revision,
                    $envelope,
                ), 'handle']);
            } catch (Throwable $e) {
                $this->packageLogger->log('media', 'warning', 'nvl.media.variation_dispatch.failed', ['media_id' => $media->id, 'exception' => $e::class], 'normal');
            }
        }
    }
}
