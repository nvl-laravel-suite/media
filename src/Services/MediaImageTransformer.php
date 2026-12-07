<?php

declare(strict_types=1);

namespace Nvl\Media\Services;

use Illuminate\Support\Str;
use Nvl\Media\Conversions\ConversionDefinition;
use Nvl\Media\Enums\MediaImageDriver;
use Nvl\Media\Exceptions\ConversionFailedException;
use Nvl\Media\Support\MediaConfiguration;
use Nvl\Support\Logging\PackageLogger;
use Spatie\Image\Enums\AlignPosition;
use Spatie\Image\Enums\Constraint;
use Spatie\Image\Enums\CropPosition;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Enums\FlipDirection;
use Spatie\Image\Enums\Orientation;
use Spatie\Image\Image;
use Throwable;

/**
 * Transforms local image files into configured Media conversion outputs.
 *
 * Owns the low-level Spatie Image manipulation pipeline for Media originals,
 * variations, and optimization flows. Storage, database writes, and URL
 * behavior remain outside this service.
 *
 * @internal
 */
class MediaImageTransformer
{
    /** Encoding quality for a definition that sets none; variation records report the same value. */
    public const int DEFAULT_QUALITY = 85;

    /** Retain the stateless package diagnostic logger. */
    public function __construct(private PackageLogger $packageLogger) {}

    /**
     * Transform an image with the given conversion definition.
     *
     * @param  string  $sourcePath  Absolute path to source image
     * @param  string  $outputPath  Absolute path for output image
     * @param  ConversionDefinition  $definition  Conversion settings
     * @return array{width: int, height: int, size: int} Resulting dimensions and file size
     *
     * @throws ConversionFailedException When processing fails
     */
    public function process(string $sourcePath, string $outputPath, ConversionDefinition $definition): array
    {
        try {
            $this->ensureOutputDirectory($outputPath);
            $startTime = microtime(true);

            $this->assertWithinPixelBudget($sourcePath);
            $driver = MediaImageDriver::resolve(config('nvl-media.image_driver', MediaImageDriver::Gd));
            $image = Image::useImageDriver($driver->spatieDriver())->loadFile($sourcePath);
            $image = $this->applyManipulations($image, $definition);
            $this->applyOutputSettings($image, $definition);
            $image->save($outputPath);

            if (! file_exists($outputPath) || filesize($outputPath) === 0) {
                throw new ConversionFailedException("Image save produced empty or missing output at [{$outputPath}].");
            }

            // Read dimensions from file headers only to avoid a full image decode.
            $dimensions = @getimagesize($outputPath);
            $width = $dimensions[0] ?? 0;
            $height = $dimensions[1] ?? 0;
            $size = filesize($outputPath);

            if ($size === false) {
                throw new ConversionFailedException("Unable to determine file size of processed image at [{$outputPath}].");
            }

            $duration = round((microtime(true) - $startTime) * 1000, 1);
            $this->packageLogger->log('media', 'debug', 'nvl.media.image_processing.completed', [
                'source' => basename($sourcePath),
                'output' => basename($outputPath),
                'conversion' => $definition->name,
                'width' => $width,
                'height' => $height,
                'size' => $size,
                'duration_ms' => $duration,
            ], 'verbose');

            return [
                'width' => $width,
                'height' => $height,
                'size' => $size,
            ];
        } catch (Throwable $e) {
            if ($e instanceof ConversionFailedException) {
                throw $e;
            }

            throw new ConversionFailedException(
                "Image processing failed: {$e->getMessage()}",
                previous: $e,
            );
        }
    }

    /**
     * Refuse a source whose header declares more pixels than the worker may decode.
     *
     * Only the header is read, so a small file that expands to a huge bitmap is rejected before the driver allocates it.
     *
     * @throws ConversionFailedException When the declared pixel count exceeds `nvl-media.image_constraints.max_pixels`
     */
    private function assertWithinPixelBudget(string $sourcePath): void
    {
        $dimensions = @getimagesize($sourcePath);

        if ($dimensions === false) {
            return;
        }

        $pixels = $dimensions[0] * $dimensions[1];
        $budget = MediaConfiguration::integer('nvl-media.image_constraints.max_pixels', 64_000_000, 1);

        if ($pixels > $budget) {
            throw new ConversionFailedException(
                "Image declares {$pixels} pixels ({$dimensions[0]}x{$dimensions[1]}); the decode budget is {$budget} pixels.",
            );
        }
    }

    /**
     * Apply all spatial and colour manipulations.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     * @return Image Manipulated image instance
     */
    private function applyManipulations(Image $image, ConversionDefinition $definition): Image
    {
        $this->applyRotation($image, $definition);
        $this->applyFlip($image, $definition);
        $this->applyResize($image, $definition);
        $this->applyColourAdjustments($image, $definition);
        $this->applyWatermark($image, $definition);
        $this->applyBackground($image, $definition);

        return $image;
    }

    /**
     * Apply rotation if specified.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyRotation(Image $image, ConversionDefinition $definition): void
    {
        if ($definition->rotationDegrees === null) {
            return;
        }

        foreach (Orientation::cases() as $orientation) {
            if ($orientation->degrees() === $definition->rotationDegrees) {
                $image->orientation($orientation);

                return;
            }
        }
    }

    /**
     * Apply flip if specified.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyFlip(Image $image, ConversionDefinition $definition): void
    {
        if ($definition->flipDirection === null) {
            return;
        }

        $direction = match ($definition->flipDirection) {
            'h' => FlipDirection::Horizontal,
            'v' => FlipDirection::Vertical,
            default => null,
        };

        if ($direction !== null) {
            $image->flip($direction);
        }
    }

    /**
     * Apply resize/crop/fit operations.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyResize(Image $image, ConversionDefinition $definition): void
    {
        if ($definition->cropWidth !== null && $definition->cropHeight !== null) {
            $this->applyCrop($image, $definition->cropWidth, $definition->cropHeight, $definition->cropPosition);
        } elseif ($definition->fitMethod !== null && $definition->fitWidth !== null && $definition->fitHeight !== null) {
            $this->applyFit($image, $definition);
        } elseif ($definition->targetWidth !== null && $definition->targetHeight !== null) {
            $image->resize(
                $definition->targetWidth,
                $definition->targetHeight,
                [Constraint::PreserveAspectRatio, Constraint::DoNotUpsize],
            );
        } elseif ($definition->targetWidth !== null) {
            $image->width($definition->targetWidth, [Constraint::PreserveAspectRatio, Constraint::DoNotUpsize]);
        } elseif ($definition->targetHeight !== null) {
            $image->height($definition->targetHeight, [Constraint::PreserveAspectRatio, Constraint::DoNotUpsize]);
        }
    }

    /**
     * Scale the image to cover the target box, then cut the box out at the requested position.
     */
    private function applyCrop(Image $image, int $width, int $height, string $position): void
    {
        if ($position === 'center') {
            $image->fit(Fit::Crop, $width, $height);

            return;
        }

        $scale = max($width / $image->getWidth(), $height / $image->getHeight());
        $image->resize((int) ceil($image->getWidth() * $scale), (int) ceil($image->getHeight() * $scale));
        $image->crop($width, $height, CropPosition::from(Str::camel($position)));
    }

    /**
     * Apply a named fit method.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyFit(Image $image, ConversionDefinition $definition): void
    {
        $fit = match ($definition->fitMethod) {
            'crop' => Fit::Crop,
            'contain' => Fit::Contain,
            'stretch' => Fit::Stretch,
            'max' => Fit::Max,
            default => Fit::Contain,
        };

        $image->fit($fit, $definition->fitWidth, $definition->fitHeight);
    }

    /**
     * Apply brightness, contrast, greyscale, sharpen, and blur.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyColourAdjustments(Image $image, ConversionDefinition $definition): void
    {
        if ($definition->brightnessAmount !== null) {
            $image->brightness($definition->brightnessAmount);
        }

        if ($definition->contrastAmount !== null) {
            $image->contrast((float) $definition->contrastAmount);
        }

        if ($definition->applyGreyscale) {
            $image->greyscale();
        }

        if ($definition->sharpenAmount !== null) {
            $image->sharpen((float) $definition->sharpenAmount);
        }

        if ($definition->blurAmount !== null) {
            $image->blur($definition->blurAmount);
        }
    }

    /**
     * Apply a watermark overlay if configured.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyWatermark(Image $image, ConversionDefinition $definition): void
    {
        if ($definition->watermarkPath === null || ! file_exists($definition->watermarkPath)) {
            return;
        }

        $position = match ($definition->watermarkPosition) {
            'top-left' => AlignPosition::TopLeft,
            'top-right' => AlignPosition::TopRight,
            'bottom-left' => AlignPosition::BottomLeft,
            'center' => AlignPosition::Center,
            default => AlignPosition::BottomRight,
        };

        $image->watermark(
            $definition->watermarkPath,
            position: $position,
            paddingX: 10,
            paddingY: 10,
            alpha: max(0, min(100, $definition->watermarkOpacity)),
        );
    }

    /**
     * Apply background colour by inserting onto a canvas.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyBackground(Image $image, ConversionDefinition $definition): void
    {
        if ($definition->backgroundColor === null) {
            return;
        }

        $image->background($definition->backgroundColor);
    }

    /**
     * Apply output format and quality settings.
     *
     * @param  Image  $image  Loaded image instance
     * @param  ConversionDefinition  $definition  Conversion settings
     */
    private function applyOutputSettings(Image $image, ConversionDefinition $definition): void
    {
        if ($definition->outputFormat !== null) {
            $image->format($definition->outputFormat);
        }

        $quality = $definition->targetQuality ?? self::DEFAULT_QUALITY;
        $image->quality($quality);
    }

    /**
     * Ensure the output directory exists.
     *
     * @param  string  $outputPath  Absolute path for output image
     */
    private function ensureOutputDirectory(string $outputPath): void
    {
        $output_dir = dirname($outputPath);

        if (! is_dir($output_dir)) {
            mkdir($output_dir, 0755, true);
        }
    }
}
