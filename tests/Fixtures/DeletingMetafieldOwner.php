<?php

declare(strict_types=1);

namespace Nvl\Metafields\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Nvl\Metafields\Traits\DeletesMetafieldsOnOwnerDelete;
use Nvl\Metafields\Traits\HasMetafields;

/**
 * Hard-deleting metafield owner exercising DeletesMetafieldsOnOwnerDelete.
 */
final class DeletingMetafieldOwner extends Model
{
    use DeletesMetafieldsOnOwnerDelete;
    use HasMetafields;

    protected $table = 'test_metafield_owners';

    protected $guarded = [];
}
