<?php

declare(strict_types=1);

namespace Nvl\Metafields\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Reference target on a native UUID key column. */
final class UuidMetafieldReference extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'test_uuid_metafield_owners';

    protected $guarded = [];
}
