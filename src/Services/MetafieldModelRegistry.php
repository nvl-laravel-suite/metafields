<?php

declare(strict_types=1);

namespace Nvl\Metafields\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Nvl\Metafields\Models\MetafieldDefinition;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionMethod;

/**
 * Resolves the one configured MetafieldDefinition extension through the shared native model identity.
 *
 * @api
 */
final class MetafieldModelRegistry
{
    /** @var class-string<MetafieldDefinition>|null */
    private ?string $definition = null;

    private bool $validated = false;

    /** Retain deployment configuration and the shared identity registry. */
    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /**
     * Resolve and freeze the concrete MetafieldDefinition class before resource compilation.
     *
     * @internal
     *
     * @return class-string<MetafieldDefinition>
     */
    public function prepare(): string
    {
        if ($this->definition !== null) {
            return $this->definition;
        }
        $configured = $this->configuration->get('nvl-metafields.models.definition', MetafieldDefinition::class);
        if (! is_string($configured)) {
            throw new InvalidArgumentException('MetafieldDefinition model configuration must name a concrete MetafieldDefinition subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, MetafieldDefinition::class);
        $this->identities->registerReplacement('metafields.definitions', MetafieldDefinition::class, $class);

        return $this->definition = $class;
    }

    /** Validate native capabilities after Laravel installs Eloquent's dispatcher.
     * @return class-string<MetafieldDefinition>
     */
    public function definitionClass(): string
    {
        $class = $this->prepare();
        if (! $this->validated) {
            $this->assertCapabilities(new $class, new MetafieldDefinition);
            $this->validated = true;
        }

        return $class;
    }

    /**
     * Resolve the immutable model from native framework entry points.
     *
     * @internal
     *
     * @return class-string<MetafieldDefinition>
     */
    public static function modelClass(): string
    {
        return Container::getInstance()->make(self::class)->definitionClass();
    }

    /**
     * Construct the configured root.
     *
     * @internal
     *
     * @param  array<string,mixed>  $attributes
     */
    public static function newInstance(array $attributes = []): MetafieldDefinition
    {
        $class = Container::getInstance()->make(self::class)->definitionClass();

        return new $class($attributes);
    }

    /**
     * Persist a package-authored attribute map.
     *
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes): MetafieldDefinition
    {
        $model = self::newInstance();
        $model->forceFill($attributes)->save();

        return $model;
    }

    /**
     * Create the exact configured query.
     *
     * @internal
     *
     * @return Builder<MetafieldDefinition>
     */
    public static function query(): Builder
    {
        return self::newInstance()->newQuery();
    }

    /** Validate required casts, canonical query hooks, and native UUID identity. */
    private function assertCapabilities(MetafieldDefinition $configured, MetafieldDefinition $base): void
    {
        foreach ($base->getCasts() as $attribute => $cast) {
            if (($configured->getCasts()[$attribute] ?? null) !== $cast) {
                throw new InvalidArgumentException('Configured models must retain required package casts.');
            }
        }
        foreach (['save', 'delete', 'increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementOrDecrement', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly', 'incrementOrDecrementEach', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
            if ((new ReflectionMethod($configured, $method))->getDeclaringClass()->getName()
                !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
            }
        }
        if ($configured->getKeyName() !== $base->getKeyName() || $configured->getKeyType() !== 'string' || $configured->getIncrementing()) {
            throw new InvalidArgumentException('Configured models must retain native UUID identity.');
        }
    }
}
