<?php

declare(strict_types=1);

namespace Nvl\Media\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Nvl\Media\Builders\MediaBuilder;
use Nvl\Media\Models\Media;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Resolves the one configured Media extension through the shared native model identity.
 *
 * @api
 */
final class MediaModelRegistry
{
    /** @var class-string<Media>|null */
    private ?string $definition = null;

    /** Retain deployment configuration and the shared identity registry. */
    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /**
     * Resolve and freeze the concrete Media class before resource compilation.
     *
     * @internal
     *
     * @return class-string<Media>
     */
    public function prepare(): string
    {
        if ($this->definition !== null) {
            return $this->definition;
        }

        $configured = $this->configuration->get('nvl-media.models.media', Media::class);

        if (! is_string($configured)) {
            throw new InvalidArgumentException('Media model configuration must name a concrete Media subclass.');
        }

        $class = (new ConfiguredModelResolver)->resolve($configured, Media::class);
        $this->assertBuilderCompatibility($class);
        $this->identities->registerReplacement('media.assets', Media::class, $class);

        return $this->definition = $class;
    }

    /**
     * Ensure configured Media subclasses preserve the MediaBuilder query contract.
     *
     * @param  class-string<Media>  $class
     */
    private function assertBuilderCompatibility(string $class): void
    {
        foreach (['newEloquentBuilder', 'newQuery', 'newModelQuery'] as $methodName) {
            $method = new ReflectionMethod($class, $methodName);
            $baseDeclaringClass = (new ReflectionMethod(Media::class, $methodName))->getDeclaringClass()->getName();

            if ($method->getDeclaringClass()->getName() === $baseDeclaringClass) {
                continue;
            }

            $returnType = $method->getReturnType();
            if (! $returnType instanceof ReflectionNamedType
                || $returnType->allowsNull()
                || ! is_a($returnType->getName(), MediaBuilder::class, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Configured Media model [%s] must return %s from %s().',
                    $class,
                    MediaBuilder::class,
                    $methodName,
                ));
            }
        }
    }

    /**
     * Resolve the configured Media model class.
     *
     * @return class-string<Media>
     */
    public function mediaClass(): string
    {
        return $this->prepare();
    }

    /**
     * Resolve the immutable model from native framework entry points.
     *
     * @internal
     *
     * @return class-string<Media>
     */
    public static function modelClass(): string
    {
        return Container::getInstance()->make(self::class)->mediaClass();
    }

    /**
     * Construct the exact configured class without retaining a request-scoped model.
     *
     * @internal
     */
    public static function newInstance(): Media
    {
        $class = Container::getInstance()->make(self::class)->mediaClass();

        return new $class;
    }

    /**
     * Persist a package-authored attribute map under the exact source assignment.
     *
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes): Media
    {
        $model = self::newInstance();
        $model->forceFill($attributes)->save();

        return $model;
    }

    /**
     * Preserve Media's public custom query builder.
     *
     * @internal
     */
    public static function query(): MediaBuilder
    {
        return self::newInstance()->newQuery();
    }
}
