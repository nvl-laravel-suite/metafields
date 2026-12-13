<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Nvl\Metafields\Enums\MetafieldTypeEnum;
use Nvl\Metafields\Models\Metafield;
use Nvl\Metafields\Models\MetafieldDefinition;
use Nvl\Metafields\Models\MetafieldDefinitionAssignment;
use Nvl\Metafields\Services\MetafieldValues;
use Nvl\Metafields\Tests\Fixtures\DeletingMetafieldOwner;
use Nvl\Metafields\Tests\Fixtures\TestMetafieldActor;
use Nvl\Metafields\Tests\Fixtures\TestMetafieldOwner;
use Nvl\Support\Enums\SystemActor;

beforeEach(function (): void {
    config()->set('nvl-metafields.owners', [
        'owner' => [
            'model' => TestMetafieldOwner::class,
            'label' => 'Test Owner',
            'runtime_status' => 'live',
        ],
        'deleting-owner' => [
            'model' => DeletingMetafieldOwner::class,
            'label' => 'Deleting Owner',
            'runtime_status' => 'live',
        ],
    ]);
    Gate::before(static fn (): bool => true);
});

it('filters owners via scopeWhereMetafieldBoolean and scopeWhereMetafieldEquals', function (): void {
    $boolDef = MetafieldDefinition::query()->create([
        'namespace' => 'shop',
        'key' => 'is_featured',
        'handle' => 'shop.is_featured',
        'type' => MetafieldTypeEnum::Boolean,
        'is_active' => true,
        'is_translatable' => false,
    ]);
    $textDef = MetafieldDefinition::query()->create([
        'namespace' => 'shop',
        'key' => 'tier',
        'handle' => 'shop.tier',
        'type' => MetafieldTypeEnum::String,
        'is_active' => true,
        'is_translatable' => false,
    ]);
    foreach ([$boolDef, $textDef] as $def) {
        MetafieldDefinitionAssignment::query()->create([
            'definition_id' => $def->id,
            'owner_type' => 'owner',
            'section' => 'general',
            'is_active' => true,
        ]);
    }

    $values = app(MetafieldValues::class);
    $featured = TestMetafieldOwner::query()->create(['name' => 'Featured']);
    $notFeatured = TestMetafieldOwner::query()->create(['name' => 'NotFeatured']);
    $unset = TestMetafieldOwner::query()->create(['name' => 'Unset']);

    $values->set($featured, 'shop.is_featured', true, SystemActor::Background);
    $values->set($featured, 'shop.tier', 'gold', SystemActor::Background);
    $values->set($notFeatured, 'shop.is_featured', false, SystemActor::Background);
    $values->set($notFeatured, 'shop.tier', 'silver', SystemActor::Background);

    expect(TestMetafieldOwner::query()->whereMetafieldBoolean('shop.is_featured', true)->pluck('name')->all())
        ->toBe(['Featured']);

    // missingIsFalse = true includes both explicit false AND owners without a row.
    expect(TestMetafieldOwner::query()->whereMetafieldBoolean('shop.is_featured', false, missingIsFalse: true)->orderBy('name')->pluck('name')->all())
        ->toBe(['NotFeatured', 'Unset']);

    // missingIsFalse = false matches only explicit false.
    expect(TestMetafieldOwner::query()->whereMetafieldBoolean('shop.is_featured', false, missingIsFalse: false)->pluck('name')->all())
        ->toBe(['NotFeatured']);

    expect(TestMetafieldOwner::query()->whereMetafieldEquals('shop.tier', 'gold')->pluck('name')->all())
        ->toBe(['Featured']);
});

it('supports MetafieldValues::syncMany() and background adoption timestamps', function (): void {
    $def = MetafieldDefinition::query()->create([
        'namespace' => 'catalog',
        'key' => 'sku',
        'handle' => 'catalog.sku',
        'type' => MetafieldTypeEnum::String,
        'is_active' => true,
        'is_translatable' => false,
    ]);
    MetafieldDefinitionAssignment::query()->create([
        'definition_id' => $def->id,
        'owner_type' => 'owner',
        'section' => 'general',
        'is_active' => true,
    ]);

    $first = TestMetafieldOwner::query()->create(['name' => 'One']);
    $second = TestMetafieldOwner::query()->create(['name' => 'Two']);
    $values = app(MetafieldValues::class);
    $explicitId = strtolower((string) Str::uuid());
    $createdAt = Carbon::parse('2024-01-10 08:00:00');
    $updatedAt = Carbon::parse('2024-02-15 09:30:00');

    // Non-background actor cannot supply adoption fields.
    $actor = TestMetafieldActor::query()->create(['name' => 'Admin']);
    expect(fn () => $values->sync($first, [[
        'definitionId' => $def->id,
        'value' => 'SKU-NO',
        'id' => $explicitId,
    ]], $actor))->toThrow(ValidationException::class);

    $results = $values->syncMany([
        [
            'owner' => $first,
            'items' => [[
                'definitionId' => $def->id,
                'value' => 'SKU-1',
                'id' => $explicitId,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ]],
        ],
        [
            'owner' => $second,
            'items' => [[
                'definitionId' => $def->id,
                'value' => 'SKU-2',
            ]],
        ],
    ], SystemActor::Background, chunkSize: 1);

    expect($results)->toHaveCount(2);
    $firstRow = $results[0]->first();
    expect($firstRow?->id)->toBe($explicitId);
    expect($firstRow?->created_at?->format('Y-m-d H:i:s'))->toBe('2024-01-10 08:00:00');
    expect($firstRow?->updated_at?->format('Y-m-d H:i:s'))->toBe('2024-02-15 09:30:00');
    expect($results[1]->first()?->value)->toBe('SKU-2');
});

it('cleans up metafields via DeletesMetafieldsOnOwnerDelete and prunes orphans via command', function (): void {
    $def = MetafieldDefinition::query()->create([
        'namespace' => 'ops',
        'key' => 'code',
        'handle' => 'ops.code',
        'type' => MetafieldTypeEnum::String,
        'is_active' => true,
        'is_translatable' => false,
    ]);
    MetafieldDefinitionAssignment::query()->create([
        'definition_id' => $def->id,
        'owner_type' => 'deleting-owner',
        'section' => 'general',
        'is_active' => true,
    ]);
    MetafieldDefinitionAssignment::query()->create([
        'definition_id' => $def->id,
        'owner_type' => 'owner',
        'section' => 'general',
        'is_active' => true,
    ]);

    $values = app(MetafieldValues::class);
    $deletingOwner = DeletingMetafieldOwner::query()->create(['name' => 'AutoClean']);
    $row = $values->set($deletingOwner, 'ops.code', 'CLEAN', SystemActor::Background);

    $deletingOwner->delete();
    expect(Metafield::query()->withTrashed()->whereKey($row->id)->exists())->toBeFalse();

    $orphanOwner = TestMetafieldOwner::query()->create(['name' => 'Orphaned']);
    $orphanRow = $values->set($orphanOwner, 'ops.code', 'ORPHAN', SystemActor::Background);
    DB::table('test_metafield_owners')->where('id', $orphanOwner->id)->delete();

    $dry = Artisan::call('nvl:metafields:prune-orphans', ['--dry-run' => true]);
    expect($dry)->toBe(0);
    expect(Artisan::output())->toContain('found 1 orphaned metafield');
    expect(Metafield::query()->withTrashed()->whereKey($orphanRow->id)->exists())->toBeTrue();

    $doctorExit = Artisan::call('nvl:metafields:doctor', ['--json' => true]);
    expect($doctorExit)->toBe(0);
    expect(json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR))->toBeArray()->toHaveKey('checks');

    $prune = Artisan::call('nvl:metafields:prune-orphans');
    expect($prune)->toBe(0);
    expect(Metafield::query()->withTrashed()->whereKey($orphanRow->id)->exists())->toBeFalse();
});
