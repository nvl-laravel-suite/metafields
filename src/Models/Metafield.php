<?php

declare(strict_types=1);

namespace Nvl\Metafields\Models;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Nvl\Metafields\Database\Factories\MetafieldFactory;
use Nvl\Metafields\Definitions\Tables\MetafieldsTables;
use Nvl\Metafields\Enums\MetafieldTypeEnum;
use Nvl\Metafields\Services\MetafieldModelRegistry;
use Nvl\Metafields\Services\Metafields\MetafieldReferenceRecordResolver;
use Nvl\Metafields\Support\MetafieldReferenceModelRegistry;
use Nvl\Support\Config\PackageStorage;
use Nvl\Support\Relations\StringBelongsTo;
use Nvl\Support\Relations\StringMorphTo;
use Nvl\Translatable\Contracts\TranslatableModel;
use Nvl\Translatable\Enums\RelatedTranslationDeletedRowPolicy;
use Nvl\Translatable\Enums\TranslationMutationPolicy;
use Nvl\Translatable\RelatedTranslationDefinition;
use Nvl\Translatable\Translatable;

/**
 * Metafield Model
 *
 * Stores the actual value of a metafield for a specific entity.
 * Supports translatable and non-translatable values, including references.
 *
 * @property string $id UUID primary key
 * @property string $definition_id Linked definition UUID
 * @property string $metafieldable_id Polymorphic owner ID
 * @property string $metafieldable_type Polymorphic owner type
 * @property string|null $referenced_id UUID of the referenced record
 * @property string|null $value Non-translatable base value
 * @property int $revision Optimistic concurrency revision
 * @property Carbon|null $created_at Creation timestamp
 * @property Carbon|null $updated_at Update timestamp
 * @property-read MetafieldDefinition $definition
 * @property-read Model $metafieldable
 *
 * @api
 *
 * @nvl-consumer-read id
 * @nvl-consumer-read definition_id
 * @nvl-consumer-read metafieldable_id
 * @nvl-consumer-read metafieldable_type
 * @nvl-consumer-read revision
 * @nvl-consumer-read created_at
 * @nvl-consumer-read updated_at
 */
class Metafield extends Model implements TranslatableModel
{
    /** @use HasFactory<MetafieldFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes { performDeleteOnModel as private performNativeDeleteOnModel; }
    use Translatable;

    /** @var (Closure(Model): void)|null */
    private ?Closure $lifecycleSourceGuard = null;

    /** @internal Preserve the owning operation's source fence through Eloquent deletion callbacks.
     * @param  Closure(Model): void  $assertSource
     */
    public function forceDeleteForLifecycle(Closure $assertSource): ?bool
    {
        $previous = $this->lifecycleSourceGuard;
        $this->lifecycleSourceGuard = $assertSource;
        try {
            return $this->forceDelete();
        } finally {
            $this->lifecycleSourceGuard = $previous;
        }
    }

    /** Recheck after deleting hooks; ordinary soft and permanent deletion retain native semantics. */
    protected function performDeleteOnModel(): void
    {
        if ($this->lifecycleSourceGuard !== null) {
            ($this->lifecycleSourceGuard)($this);
        }
        $this->performNativeDeleteOnModel();
    }

    public function delete(): ?bool
    {
        if ($this->lifecycleSourceGuard !== null) {
            ($this->lifecycleSourceGuard)($this);
        }

        return parent::delete();
    }

    public const string TABLE = MetafieldsTables::Metafields;

    protected $table = self::TABLE;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'revision' => 1,
    ];

    /**
     * @return MetafieldFactory
     */
    protected static function newFactory(): Factory
    {
        return MetafieldFactory::new();
    }

    protected $fillable = [
        'definition_id',
        'metafieldable_id',
        'metafieldable_type',
        'referenced_id',
        'value',
        'revision',
    ];

    /**
     * Configure translation options.
     */
    protected function defineTranslations(): RelatedTranslationDefinition
    {
        return new RelatedTranslationDefinition(
            translationModel: MetafieldTranslation::class,
            foreignKey: 'metafield_id',
            fields: ['value'],
            mutationPolicy: TranslationMutationPolicy::OwningServiceOnly,
            deletedRowPolicy: RelatedTranslationDeletedRowPolicy::KeepHistory,
        );
    }

    /**
     * Return package-owned casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['revision' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (Metafield $metafield): void {
            if (! $metafield->isDirty('revision')) {
                $revision = $metafield->getOriginal('revision');
                $metafield->revision = (is_int($revision) ? $revision : 0) + 1;
            }
        });
    }

    /**
     * Get the definition relationship.
     *
     * @return BelongsTo<MetafieldDefinition, $this>
     */
    public function definition(): BelongsTo
    {
        return $this->belongsTo(MetafieldModelRegistry::modelClass(), 'definition_id');
    }

    /**
     * Get the polymorphic owner relationship.
     *
     * @return MorphTo<Model, $this>
     */
    public function metafieldable(): MorphTo
    {
        return StringMorphTo::forModel($this, 'metafieldable_id', 'metafieldable_type', 'metafieldable');
    }

    /**
     * Use StringBelongsTo for varchar metafieldable_id lookups so whereHasMorph('metafieldable', ...) works on PostgreSQL UUID owners.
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
        if ($foreignKey === 'metafieldable_id') {
            return new StringBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    /**
     * Get the resolved value of the metafield.
     */
    public function getValue(?string $locale = null): mixed
    {
        if ($this->definition->type === MetafieldTypeEnum::Reference) {
            return $this->resolveReference();
        }

        if ($this->definition->type === MetafieldTypeEnum::ReferenceList) {
            $identifiers = (array) $this->definition->type->cast($this->value);
            $references = Container::getInstance()->make(MetafieldReferenceRecordResolver::class)
                ->resolveMany($this->definition->referenced_model_type, $identifiers);

            return collect($identifiers)
                ->map(static fn (mixed $identifier): ?Model => is_string($identifier) || is_int($identifier)
                    ? ($references[(string) $identifier] ?? null)
                    : null)
                ->filter()
                ->values();
        }

        if ($this->definition->is_translatable) {
            $val = $this->translated('value', $locale);

            return $this->definition->type->cast($val);
        }

        return $this->definition->type->cast($this->value);
    }

    /**
     * Resolve the reference model if type is REFERENCE.
     */
    protected function resolveReference(): ?Model
    {
        if (! $this->referenced_id || ! $this->definition->referenced_model_type) {
            return null;
        }

        return MetafieldReferenceModelRegistry::findReferencedRecord(
            $this->definition->referenced_model_type,
            $this->referenced_id,
        );
    }

    /** Resolve the configured package storage table. */
    public function getTable(): string
    {
        return MetafieldsTables::get(MetafieldsTables::Metafields);
    }

    /** Resolve the package connection through shared infrastructure defaults. */
    public function getConnectionName(): ?string
    {
        return PackageStorage::connectionName($this->connection ?? PackageStorage::connection('metafields') ?? parent::getConnectionName());
    }
}
