<?php

declare(strict_types=1);

namespace Nvl\Media\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Nvl\Media\Conversions\ConversionDefinition;
use Nvl\Media\Models\Media;
use Nvl\Media\Services\MediaModelRegistry;
use Nvl\Media\Services\MediaVariations;
use Nvl\Media\Support\MediaQueueConfiguration;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Facades\PackageLog;
use Throwable;

/** GenerateImageVariationJob: queued generation of a single image variation for a media record. */
final class GenerateImageVariationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries;

    public int $timeout;

    public int $uniqueFor;

    public readonly ConversionDefinition $definition;

    /**
     * @param  array<string, mixed>|ConversionDefinition  $presetConfig
     */
    public function __construct(
        public readonly string $mediaId,
        public readonly string $presetName,
        array|ConversionDefinition $presetConfig,
        public readonly int $sourceRevision = 1,
    ) {
        $this->definition = $presetConfig instanceof ConversionDefinition
            ? $presetConfig
            : ConversionDefinition::fromPreset($presetName, $presetConfig);
        $this->tries = MediaQueueConfiguration::jobInteger('generate', 'tries', 3);
        $this->timeout = MediaQueueConfiguration::jobInteger('generate', 'timeout', 60);
        $this->uniqueFor = MediaQueueConfiguration::jobInteger('generate', 'unique_for', 1800);
        $this->onQueue($this->definition->queueName ?? MediaQueueConfiguration::name());
        $this->onConnection(MediaQueueConfiguration::connection());
    }

    /**
     * Return the queue uniqueness key for one media variation preset.
     */
    public function uniqueId(): string
    {
        return $this->mediaId.':'.$this->sourceRevision.':'.$this->presetName;
    }

    /**
     * Execute the job.
     */
    public function handle(MediaVariations $action): void
    {
        $media = MediaModelRegistry::query()->find($this->mediaId);

        if ($media === null) {
            PackageLog::log('media', 'warning', 'nvl.media.variation.missing', [
                'media_id' => $this->mediaId,
            ], 'normal');

            return;
        }

        if ($media->revision !== $this->sourceRevision) {
            PackageLog::log('media', 'info', 'nvl.media.variation.stale', [
                'media_id' => $this->mediaId,
                'expected_revision' => $this->sourceRevision,
                'current_revision' => $media->revision,
            ], 'normal');

            return;
        }

        if (! $media->isAvailable() || ! $media->type->supportsConversions()) {
            return;
        }

        try {
            $action->generate(SystemActor::Background, $media, $this->definition, $this->sourceRevision);
        } catch (Throwable $e) {
            PackageLog::log('media', 'warning', 'nvl.media.variation.failed', [
                'preset' => $this->presetName,
                'media_id' => $this->mediaId,
                'error' => $e->getMessage(),
            ], 'normal');

            throw $e;
        }
    }

    /**
     * @return array<int, string>
     */
    public function tags(): array
    {
        return ['media-variation', "media:{$this->mediaId}", "preset:{$this->presetName}"];
    }

    /**
     * Return the configured retry delays in seconds.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return MediaQueueConfiguration::backoff('generate', [10, 30, 90]);
    }

    /**
     * Record a terminal queue failure without exposing storage details.
     */
    public function failed(?Throwable $exception): void
    {
        PackageLog::log('media', 'error', 'nvl.media.variation.exhausted', [
            'media_id' => $this->mediaId,
            'preset' => $this->presetName,
            'exception' => $exception?->getMessage(),
        ], 'normal');
    }
}
