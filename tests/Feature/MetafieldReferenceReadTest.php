<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Nvl\Metafields\Contracts\MetafieldBatchAuthorization;
use Nvl\Metafields\Models\Metafield;
use Nvl\Metafields\Services\MetafieldDefinitions;
use Nvl\Metafields\Services\MetafieldReader;
use Nvl\Metafields\Services\MetafieldValues;
use Nvl\Metafields\Tests\Fixtures\BatchMetafieldPolicy;
use Nvl\Metafields\Tests\Fixtures\TestMetafieldOwner;
use Nvl\Metafields\Tests\Fixtures\UuidMetafieldReference;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Owners\OwnerBatch;

beforeEach(function (): void {
    foreach (['create', 'write', 'read'] as $ability) {
        Gate::define('metafields.'.$ability, static fn (SystemActor $actor): bool => $actor === SystemActor::Background);
    }
    Gate::define('metafields.owner', static fn (SystemActor $actor): bool => true);
    Gate::define('metafields.reference', static fn (SystemActor $actor): bool => true);
    config([
        'nvl-metafields.authorization.owner_ability' => 'metafields.owner',
        'nvl-metafields.authorization.reference_ability' => 'metafields.reference',
        'nvl-translatable.locales' => ['en'],
        'nvl-metafields.owners' => ['products' => ['model' => TestMetafieldOwner::class, 'label' => 'Products', 'sections' => ['general']]],
    ]);
    foreach (['related' => 'reference', 'bundle' => 'reference_list'] as $key => $type) {
        app(MetafieldDefinitions::class)->create([
            'namespace' => 'product', 'key' => $key, 'type' => $type, 'referencedModelType' => 'products',
            'assignment' => ['ownerType' => 'products', 'section' => 'general'],
            'translations' => ['en' => ['title' => ucfirst($key)]],
        ], SystemActor::Background);
    }
});

it('resolves a reference list in stored order with a query count independent of its size', function (): void {
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $targets = collect(range(1, 5))->map(static fn (int $number): TestMetafieldOwner => TestMetafieldOwner::query()->create(['name' => 'Target '.$number]));
    $ids = $targets->map(static fn (TestMetafieldOwner $target): string => (string) $target->id)->reverse()->values()->all();
    $measure = function (array $ids) use ($owner): array {
        $existing = Metafield::query()->first();
        $value = app(MetafieldValues::class)->set($owner, 'product.bundle', $ids, SystemActor::Background, null, $existing?->revision);
        $value = Metafield::query()->with('definition')->findOrFail($value->id);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $resolved = $value->getValue();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$resolved->map(static fn (TestMetafieldOwner $target): string => (string) $target->id)->all(), $queries];
    };

    [$one, $oneQueries] = $measure([$ids[0]]);
    [$many, $manyQueries] = $measure([...$ids, $ids[0]]);

    expect($one)->toBe([$ids[0]])
        ->and($many)->toBe([...$ids, $ids[0]])
        ->and($manyQueries)->toBe($oneQueries);
});

it('omits reference list targets that no longer exist', function (): void {
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $kept = TestMetafieldOwner::query()->create(['name' => 'Kept']);
    $removed = TestMetafieldOwner::query()->create(['name' => 'Removed']);
    $value = app(MetafieldValues::class)->set($owner, 'product.bundle', [(string) $removed->id, (string) $kept->id], SystemActor::Background);
    $removed->delete();

    expect(Metafield::query()->findOrFail($value->id)->getValue()->map(static fn (TestMetafieldOwner $target): int => $target->id)->all())->toBe([$kept->id]);
});

it('rejects identifiers an integer reference key cannot hold instead of sending them to the database', function (string $suffix, string $prefix): void {
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $target = TestMetafieldOwner::query()->create(['name' => 'Target']);
    $identifier = $prefix.$target->id.$suffix;

    expect(fn () => app(MetafieldValues::class)->set($owner, 'product.related', $identifier, SystemActor::Background))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(MetafieldValues::class)->set($owner, 'product.bundle', [$identifier], SystemActor::Background))
        ->toThrow(ValidationException::class)
        ->and(Metafield::query()->count())->toBe(0);
})->with([
    'trailing text' => ['abc', ''],
    'exponent' => ['e1', ''],
    'leading zero' => ['', '0'],
    'explicit sign' => ['', '+'],
    'out of range' => ['99999999999999999999', ''],
    'text only' => ['', 'target-'],
]);

it('stores padded reference-list items and defaults in the form batch reads resolve', function (bool $asJson): void {
    app()->instance(MetafieldBatchAuthorization::class, new BatchMetafieldPolicy);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $defaulted = TestMetafieldOwner::query()->create(['name' => 'Defaulted']);
    $target = TestMetafieldOwner::query()->create(['name' => 'Target']);
    $padded = [' '.$target->id.' ', $target->id];
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'defaulted_bundle', 'type' => 'reference_list', 'referencedModelType' => 'products',
        'defaultValue' => $asJson ? json_encode($padded, JSON_THROW_ON_ERROR) : $padded,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Defaulted bundle']],
    ], SystemActor::Background);
    $value = app(MetafieldValues::class)->set($owner, 'product.bundle', $padded, SystemActor::Background);

    $result = app(MetafieldReader::class)->forOwners([$owner, $defaulted], SystemActor::Background);

    expect(Metafield::query()->findOrFail($value->id)->getRawOriginal('value'))->toBe(json_encode([(string) $target->id, (string) $target->id]))
        ->and($definition->getSerializableDefaultValue())->toBe([(string) $target->id, (string) $target->id])
        ->and($result['order'])->toHaveCount(2);
})->with(['array' => false, 'JSON string' => true]);

it('stores upper-case UUID references lower-cased in the form batch reads resolve', function (): void {
    app()->instance(MetafieldBatchAuthorization::class, new class extends BatchMetafieldPolicy
    {
        /** @param Builder<Model> $query */
        public function scopeReferenceTargets(Authenticatable|SystemActor $actor, Builder $query, string $registeredReference, OwnerBatch $owners): void {}
    });
    config(['nvl-metafields.reference_models.uuid_targets' => UuidMetafieldReference::class]);
    foreach (['uuid_related' => 'reference', 'uuid_bundle' => 'reference_list'] as $key => $type) {
        app(MetafieldDefinitions::class)->create([
            'namespace' => 'product', 'key' => $key, 'type' => $type, 'referencedModelType' => 'uuid_targets',
            'assignment' => ['ownerType' => 'products', 'section' => 'general'],
            'translations' => ['en' => ['title' => $key]],
        ], SystemActor::Background);
    }
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $target = UuidMetafieldReference::query()->create();
    $upper = strtoupper($target->id);

    $single = app(MetafieldValues::class)->set($owner, 'product.uuid_related', $upper, SystemActor::Background);
    $list = app(MetafieldValues::class)->set($owner, 'product.uuid_bundle', [$upper], SystemActor::Background);
    $result = app(MetafieldReader::class)->forOwners([$owner], SystemActor::Background);

    expect($single->referenced_id)->toBe($target->id)
        ->and(Metafield::query()->findOrFail($list->id)->getRawOriginal('value'))->toBe(json_encode([$target->id]))
        ->and($result['order'])->toHaveCount(1);
});
