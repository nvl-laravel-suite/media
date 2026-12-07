<?php

declare(strict_types=1);

namespace Nvl\Media\Support;

use BackedEnum;
use Nvl\Media\Enums\ImageCompression;
use Nvl\Media\Enums\ImageFit;
use Nvl\Media\Enums\ImageFormat;
use Nvl\Media\Enums\MediaImageDriver;

/**
 * Normalizes typed image-format, preset, and output-conversion configuration.
 */
final class MediaImageConfiguration
{
    /**
     * Resolve normalized image variation presets, optionally filtered by label.
     *
     * @param  list<string>|null  $names
     * @return array<string, array<string, mixed>>
     */
    public static function presets(?array $names = null, bool $enabledOnly = true): array
    {
        $configuredPresets = config('nvl-media.image_variation_presets', []);

        if (! is_array($configuredPresets)) {
            return [];
        }

        $requested = is_array($names) && $names !== [] ? array_flip($names) : null;
        $resolved = [];

        foreach ($configuredPresets as $name => $preset) {
            if (! is_string($name)
                || $name === ''
                || ! is_array($preset)
                || ($requested !== null && ! isset($requested[$name]))
                || ($enabledOnly && ! (bool) ($preset['enabled'] ?? true))) {
                continue;
            }

            $resolved[$name] = self::normalizePreset($preset);
        }

        return $resolved;
    }

    /**
     * Resolve the normalized full-size output conversion for a source format.
     *
     * Skipped formats never get one. A source already in the target format still gets the conversion while it
     * carries a size bound (`max_size`, `width` or `height`), so an oversized upload in that format is bounded too;
     * without a bound it would only re-encode the source into its own format and is skipped.
     *
     * @return array<string, mixed>|null
     */
    public static function outputConversion(string $sourceExtension): ?array
    {
        $configured = config('nvl-media.output_conversion', []);

        if (! is_array($configured) || ! (bool) ($configured['enabled'] ?? false)) {
            return null;
        }

        $source = mb_strtolower($sourceExtension);
        $skipFormats = self::stringList($configured['skip_formats'] ?? ['svg', 'gif']);
        $normalized = self::normalizePreset($configured);
        $target = $normalized['format'] ?? null;
        $bounded = isset($normalized['max_size']) || isset($normalized['width']) || isset($normalized['height']);

        if (in_array($source, $skipFormats, true)
            || (! $bounded && is_string($target) && self::equivalentExtensions($source, $target))) {
            return null;
        }

        return $normalized;
    }

    /**
     * Whether the configured driver can decode a source format at all.
     *
     * GD reads raster formats only, so queued SVG or ICO variations would fail on every attempt.
     */
    public static function driverDecodes(string $sourceExtension): bool
    {
        return MediaImageDriver::resolve(config('nvl-media.image_driver', MediaImageDriver::Gd)) !== MediaImageDriver::Gd
            || ! in_array(mb_strtolower($sourceExtension), ['svg', 'ico'], true);
    }

    /**
     * Normalize one preset and inherit defaults from its image-format profile.
     *
     * @param  array<array-key, mixed>  $preset
     * @return array<string, mixed>
     */
    public static function normalizePreset(array $preset): array
    {
        $normalized = self::stringKeyed($preset);
        $format = isset($normalized['format'])
            ? ImageFormat::resolve($normalized['format'])
            : null;
        $profile = $format instanceof ImageFormat ? self::formatProfile($format) : [];
        $normalized = array_replace($profile, $normalized);

        if ($format instanceof ImageFormat) {
            $normalized['format'] = $format->value;
        }

        if (isset($normalized['fit'])) {
            $normalized['fit'] = ImageFit::resolve($normalized['fit'])->value;
        }

        if (isset($normalized['compression'])) {
            $compression = ImageCompression::resolve($normalized['compression']);
            $normalized['compression'] = $compression->value;

            if ($compression === ImageCompression::Lossless) {
                $normalized['quality'] = 100;
            }
        }

        return $normalized;
    }

    /**
     * Resolve a normalized compression and quality profile for one format.
     *
     * @return array<string, mixed>
     */
    private static function formatProfile(ImageFormat $format): array
    {
        $profiles = config('nvl-media.image_formats', []);

        if (! is_array($profiles)) {
            return [];
        }

        $profile = $profiles[$format->value] ?? [];

        return is_array($profile) ? self::stringKeyed($profile) : [];
    }

    /**
     * Normalize JPEG aliases when comparing source and output formats.
     */
    private static function equivalentExtensions(string $source, string $target): bool
    {
        $source = $source === 'jpeg' ? 'jpg' : $source;
        $target = $target === 'jpeg' ? 'jpg' : $target;

        return $source === $target;
    }

    /**
     * Retain only string-keyed configuration entries.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $values): array
    {
        $normalized = [];

        foreach ($values as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value instanceof BackedEnum ? $value->value : $value;
            }
        }

        return $normalized;
    }

    /**
     * Retain only lowercase non-empty string values.
     *
     * @return list<string>
     */
    private static function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_map(
            static fn (string $value): string => mb_strtolower($value),
            array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== ''),
        ));
    }

    private function __construct() {}
}
