<?php

declare(strict_types=1);

namespace Nvl\Metafields\Models;

use Closure;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Nvl\Metafields\Database\Factories\MetafieldTranslationFactory;
use Nvl\Metafields\Definitions\Tables\MetafieldsTables;
use Nvl\Support\Config\PackageStorage;

/**
 * MetafieldTranslation Model
 *
 * Stores translations for translatable metafield values.
 *
 * @property string $id UUID primary key
 * @property string $metafield_id Parent metafield UUID
 * @property string $locale Locale code (en, bg)
 * @property string|null $value Translated value string
 * @property-read Metafield $metafield
 *
 * @api
 *
 * @nvl-consumer-read id
 */
class MetafieldTranslation extends Model
{
    /** @use HasFactory<MetafieldTranslationFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes { performDeleteOnModel as private performNativeDeleteOnModel; }

    /** @var (Closure(Model): void)|null */
    private ?Closure $lifecycleSourceGuard = null;

    /** @internal Preserve the owning operation's source fence through Eloquent deletion callbacks.
     * @param  Closure(Model): void  $assertSource
     */
    public function deleteForLifecycle(Closure $assertSource): ?bool
    {
        $previous = $this->lifecycleSourceGuard;
        $this->lifecycleSourceGuard = $assertSource;
        try {
            return $this->forceDelete();
        } finally {
            $this->lifecycleSourceGuard = $previous;
        }
    }

    /** Recheck after deleting hooks immediately before the native DELETE. */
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

    public const string TABLE = MetafieldsTables::I18n;

    protected $table = self::TABLE;

    protected $fillable = [
        'metafield_id',
        'locale',
        'value',
    ];

    /**
     * Return the canonical metafield value for this locale row.
     *
     * @return BelongsTo<Metafield, $this>
     */
    public function metafield(): BelongsTo
    {
        return $this->belongsTo(Metafield::class, 'metafield_id');
    }

    /** Resolve the configured package storage table. */
    public function getTable(): string
    {
        return MetafieldsTables::get(MetafieldsTables::I18n);
    }

    /** Resolve the package connection through shared infrastructure defaults. */
    public function getConnectionName(): ?string
    {
        return PackageStorage::connectionName($this->connection ?? PackageStorage::connection('metafields') ?? parent::getConnectionName());
    }

    /**
     * Return the package's runtime fixture factory.
     *
     * @internal
     *
     * @return MetafieldTranslationFactory
     */
    protected static function newFactory(): Factory
    {
        return MetafieldTranslationFactory::new();
    }
}
