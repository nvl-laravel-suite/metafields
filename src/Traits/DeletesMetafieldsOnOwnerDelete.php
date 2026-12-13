<?php

declare(strict_types=1);

namespace Nvl\Metafields\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Nvl\Metafields\Models\Metafield;
use Nvl\Metafields\Models\MetafieldTranslation;
use Nvl\Metafields\Support\MetafieldOwnerPredicate;
use Nvl\Support\Owners\OwnerIdentifier;

/**
 * Opt-in lifecycle hook that deletes an owner's metafield values on permanent owner deletion.
 *
 * Soft-deleted owners retain their metafields until permanently force-deleted.
 *
 * @api
 */
trait DeletesMetafieldsOnOwnerDelete
{
    protected static function bootDeletesMetafieldsOnOwnerDelete(): void
    {
        $cleanup = static function (Model $owner): void {
            $ownerId = OwnerIdentifier::normalize($owner->getKey(), 'Metafield owner');
            if ($ownerId === null) {
                return;
            }

            $morphType = $owner->getMorphClass();

            while (true) {
                $query = Metafield::query()->withTrashed();
                MetafieldOwnerPredicate::equal($query, 'metafieldable_type', $morphType);
                MetafieldOwnerPredicate::equal($query, 'metafieldable_id', $ownerId);

                $ids = $query
                    ->orderBy('id')
                    ->limit(100)
                    ->pluck('id')
                    ->filter(static fn (mixed $id): bool => is_string($id))
                    ->values()
                    ->all();

                if ($ids === []) {
                    break;
                }

                MetafieldTranslation::query()->withTrashed()->whereIn('metafield_id', $ids)->forceDelete();
                Metafield::query()->withTrashed()->whereIn('id', $ids)->forceDelete();
            }
        };

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::registerModelEvent('forceDeleted', $cleanup);
        } else {
            static::deleted($cleanup);
        }
    }
}
