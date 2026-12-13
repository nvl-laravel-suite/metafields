<?php

declare(strict_types=1);

namespace Nvl\Metafields\Traits;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use InvalidArgumentException;
use Nvl\Metafields\Contracts\MetafieldBatchAuthorization;
use Nvl\Metafields\Enums\MetafieldTypeEnum;
use Nvl\Metafields\Models\Metafield;
use Nvl\Metafields\Models\MetafieldDefinition;
use Nvl\Metafields\Relations\StringMorphMany;
use Nvl\Metafields\Services\MetafieldModelRegistry;
use Nvl\Metafields\Services\Metafields\OwnerMetafieldQueryAdapter;
use Nvl\Metafields\Support\MetafieldOwnerPredicate;
use Nvl\Support\Enums\SystemActor;

/**
 * HasMetafields
 *
 * Provides the owner-to-metafields morph relation and encapsulated typed owner query scopes.
 *
 * @api
 *
 * @nvl-consumer-relation metafields
 */
trait HasMetafields
{
    /**
     * Compare stored scalar values; missing/default-only fields never match.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWhereNvlMetafield(Builder $query, string $handle, string|int|float|bool|null $value, Authenticatable|SystemActor $actor, MetafieldBatchAuthorization $policy, string $operator = '='): Builder
    {
        return Container::getInstance()->make(OwnerMetafieldQueryAdapter::class)->apply($query, $handle, $value, $actor, $policy, $operator);
    }

    /**
     * Filter owners by a boolean metafield using the package's own storage encoding.
     *
     * When $expected is false and $missingIsFalse is true, owners without a stored row (or with a null value) also match.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWhereMetafieldBoolean(
        Builder $query,
        string $handle,
        bool $expected,
        bool $missingIsFalse = true,
    ): Builder {
        $definition = MetafieldModelRegistry::query()
            ->active()
            ->where('active_handle', $handle)
            ->first();

        if (! $definition instanceof MetafieldDefinition) {
            return $expected === false && $missingIsFalse
                ? $query
                : $query->whereRaw('1 = 0');
        }

        if ($definition->type !== MetafieldTypeEnum::Boolean) {
            throw new InvalidArgumentException("Metafield [{$handle}] is not a boolean definition.");
        }

        $owner = $query->getModel();
        $metafield = new Metafield;
        $values = Metafield::query()->where('definition_id', $definition->id);
        MetafieldOwnerPredicate::equal($values, $metafield->qualifyColumn('metafieldable_type'), $owner->getMorphClass());
        MetafieldOwnerPredicate::columns($values, $metafield->qualifyColumn('metafieldable_id'), $owner->getQualifiedKeyName());

        if ($expected) {
            $encodedTrue = $this->encodeBooleanMetafieldValue(true);
            MetafieldOwnerPredicate::equal($values, $metafield->qualifyColumn('value'), $encodedTrue);

            return $query->whereExists($values->selectRaw('1')->toBase());
        }

        if ($missingIsFalse) {
            $encodedTrue = $this->encodeBooleanMetafieldValue(true);
            MetafieldOwnerPredicate::equal($values, $metafield->qualifyColumn('value'), $encodedTrue);

            return $query->whereNotExists($values->selectRaw('1')->toBase());
        }

        $encodedFalse = $this->encodeBooleanMetafieldValue(false);
        MetafieldOwnerPredicate::equal($values, $metafield->qualifyColumn('value'), $encodedFalse);

        return $query->whereExists($values->selectRaw('1')->toBase());
    }

    /**
     * Encode a boolean value via Metafields' canonical storage codec.
     */
    private function encodeBooleanMetafieldValue(bool $value): string
    {
        $encoded = MetafieldTypeEnum::Boolean->storeCast($value);
        if (! is_string($encoded) && ! is_int($encoded) && ! is_float($encoded)) {
            throw new InvalidArgumentException('Boolean metafield encoding must produce a scalar value.');
        }

        return (string) $encoded;
    }

    /**
     * Filter owners by an exact stored metafield scalar value using the package's own encoder.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWhereMetafieldEquals(
        Builder $query,
        string $handle,
        string|int|float|bool|null $value,
    ): Builder {
        $definition = MetafieldModelRegistry::query()
            ->active()
            ->where('active_handle', $handle)
            ->first();

        if (! $definition instanceof MetafieldDefinition) {
            return $query->whereRaw('1 = 0');
        }

        $owner = $query->getModel();
        $metafield = new Metafield;
        $values = Metafield::query()->where('definition_id', $definition->id);
        MetafieldOwnerPredicate::equal($values, $metafield->qualifyColumn('metafieldable_type'), $owner->getMorphClass());
        MetafieldOwnerPredicate::columns($values, $metafield->qualifyColumn('metafieldable_id'), $owner->getQualifiedKeyName());

        if ($value === null) {
            $values->whereNull($metafield->qualifyColumn('value'));
        } else {
            $encoded = $definition->type->storeCast($value);
            if (! is_string($encoded) && ! is_int($encoded) && ! is_float($encoded)) {
                throw new InvalidArgumentException("Metafield [{$handle}] value cannot be compared as a scalar.");
            }
            MetafieldOwnerPredicate::equal($values, $metafield->qualifyColumn('value'), (string) $encoded);
        }

        return $query->whereExists($values->selectRaw('1')->toBase());
    }

    /**
     * @return MorphMany<Metafield, $this>
     *
     * @internal
     */
    public function metafields(): MorphMany
    {
        $related = new Metafield;

        return new StringMorphMany(
            $related->newQuery(),
            $this,
            $related->qualifyColumn('metafieldable_type'),
            $related->qualifyColumn('metafieldable_id'),
            $this->getKeyName(),
        );
    }
}
