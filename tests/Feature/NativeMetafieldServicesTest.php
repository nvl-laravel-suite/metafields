<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Nvl\Metafields\Contracts\MetafieldBatchAuthorization;
use Nvl\Metafields\Enums\MetafieldAbility;
use Nvl\Metafields\Events\MetafieldSet;
use Nvl\Metafields\Events\MetafieldsSynced;
use Nvl\Metafields\Exceptions\InvalidMetafieldMutationException;
use Nvl\Metafields\Exceptions\StaleMetafieldVersionException;
use Nvl\Metafields\Models\Metafield;
use Nvl\Metafields\Models\MetafieldDefinition;
use Nvl\Metafields\Services\MetafieldDefinitions;
use Nvl\Metafields\Services\MetafieldReader;
use Nvl\Metafields\Services\MetafieldValues;
use Nvl\Metafields\Tests\Fixtures\BatchMetafieldPolicy;
use Nvl\Metafields\Tests\Fixtures\BatchSoftDeletingMetafieldOwner;
use Nvl\Metafields\Tests\Fixtures\TestMetafieldActor;
use Nvl\Metafields\Tests\Fixtures\TestMetafieldOwner;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Ownership\Contracts\OwnershipQueueContext;
use Nvl\Support\Ownership\Enums\OwnershipContextMode;
use Nvl\Support\Ownership\Exceptions\OwnershipViolation;
use Nvl\Support\Ownership\Services\DisabledOwnershipQueueContext;
use Nvl\Support\Ownership\Services\OwnershipResourceRegistry;
use Nvl\Translatable\Enums\TranslationSyncMode;
use Nvl\Translatable\Exceptions\InvalidLocaleException;

beforeEach(function (): void {
    foreach (['create', 'update', 'archive', 'delete', 'grant', 'revoke', 'import', 'write', 'read'] as $ability) {
        Gate::define('metafields.'.$ability, static fn (SystemActor $actor): bool => $actor === SystemActor::Background);
    }
    Gate::define('metafields.owner', static fn (SystemActor $actor, string $ability): bool => $ability !== MetafieldAbility::ViewOwner->value);
    config([
        'nvl-metafields.authorization.owner_ability' => 'metafields.owner',
        'nvl-translatable.locales' => ['en', 'bg'],
        'nvl-translatable.fallback_locales' => ['en'],
        'nvl-metafields.owners' => ['products' => ['model' => TestMetafieldOwner::class, 'label' => 'Products', 'sections' => ['general']]],
    ]);
});

it('enforces per-record assignments in single and batched reads, defaults and writes', function (): void {
    Gate::define('metafields.owner', static fn (SystemActor $actor): bool => true);
    app()->instance(MetafieldBatchAuthorization::class, new BatchMetafieldPolicy);
    $definitions = app(MetafieldDefinitions::class);
    $reader = app(MetafieldReader::class);
    $values = app(MetafieldValues::class);
    $actor = SystemActor::Background;
    $create = static fn (string $key, ?array $scopes): MetafieldDefinition => $definitions->create([
        'namespace' => 'visible', 'key' => $key, 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general', 'ownerScopes' => $scopes],
        'translations' => ['en' => ['title' => $key]],
        'defaultValue' => 'Shared default', 'isFilterable' => true,
    ], $actor);
    $specific = $create('special', ['digital']);
    $all = $create('shared', null);
    $digital = TestMetafieldOwner::query()->create(['name' => 'Digital', 'category' => 'digital']);
    $physical = TestMetafieldOwner::query()->create(['name' => 'Physical', 'category' => 'physical']);
    $none = TestMetafieldOwner::query()->create(['name' => 'Unclassified']);

    expect($reader->forOwner($digital, $actor)->pluck('definition.id')->all())->toEqualCanonicalizing([$specific->id, $all->id])
        ->and($reader->forOwner($physical, $actor)->pluck('definition.id')->all())->toBe([$all->id])
        ->and($reader->forOwner($none, $actor)->pluck('definition.id')->all())->toBe([$all->id]);
    $batch = $reader->forOwners([$digital, $physical], $actor);
    expect($batch['owners']->{TestMetafieldOwner::class}->{(string) $digital->getKey()}->fields)->toHaveCount(2)
        ->and($batch['owners']->{TestMetafieldOwner::class}->{(string) $physical->getKey()}->fields)->toHaveCount(1)
        ->and(fn () => $create('forged', ['unknown']))->toThrow(ValidationException::class)
        ->and(fn () => $values->set($physical, 'visible.special', 'Forged', $actor))->toThrow(ValidationException::class);

    $record = $values->set($digital, 'visible.special', 'Current', $actor);
    expect($record?->getValue())->toBe('Current')
        ->and(TestMetafieldOwner::query()->whereNvlMetafield('visible.special', 'Current', $actor, new BatchMetafieldPolicy)->exists())->toBeTrue();
    $digital->update(['category' => 'physical']);
    expect($reader->forOwner($digital, $actor)->pluck('definition.id')->all())->toBe([$all->id])
        ->and(TestMetafieldOwner::query()->whereNvlMetafield('visible.special', 'Current', $actor, new BatchMetafieldPolicy)->exists())->toBeFalse();
});

it('does not hand former owner localized values to a reused key after its deletion lifecycle', function (): void {
    Gate::define('metafields.owner', static fn (SystemActor $actor, string $ability): bool => true);
    app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'lifecycle', 'type' => 'string', 'isTranslatable' => true,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Lifecycle']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Former owner']);
    app(MetafieldValues::class)->set($owner, 'product.lifecycle', 'Former private value', SystemActor::Background, 'en');
    $key = $owner->getKey();
    Gate::define('metafields.purge', static fn (SystemActor $actor): bool => true);
    $owner->getConnection()->transaction(function () use ($owner): void {
        app(MetafieldValues::class)->purgeBeforeOwnerDeletion($owner, SystemActor::Background);
        $owner->delete();
    });
    TestMetafieldOwner::query()->create(['id' => $key, 'name' => 'Replacement owner']);
    $replacement = TestMetafieldOwner::query()->findOrFail($key);

    expect(app(MetafieldReader::class)->forOwner($replacement, SystemActor::Background, 'en')->sole()['value'])->toBeNull();
});

it('indexes definition-scoped owner value lookups independently of the owner-leading identity', function (): void {
    $indexes = (new Metafield)->getConnection()->getSchemaBuilder()->getIndexes((new Metafield)->getTable());

    expect(array_values(array_filter($indexes, static fn (array $index): bool => array_slice($index['columns'], 0, 2) === ['definition_id', 'metafieldable_type'])))->not->toBeEmpty();
});

it('keeps all resources unscoped and captures ordinary queued work without Ownership', function (): void {
    config(['nvl-ownership.enabled' => false]);
    $resources = app(OwnershipResourceRegistry::class)->all();

    expect($resources)->toHaveKey('metafields.catalog-grants');
    foreach ($resources as $resource) {
        expect($resource->ownership->strategy)->toBe('unscoped')
            ->and($resource->immutableFields)->toBe([]);
    }

    $queue = app(OwnershipQueueContext::class);
    expect($queue)->toBeInstanceOf(DisabledOwnershipQueueContext::class);
    $envelope = $queue->captureUnowned();

    expect($envelope->context()->mode)->toBe(OwnershipContextMode::Disabled)
        ->and($queue->run($envelope, static fn (): string => 'ordinary work'))->toBe('ordinary work');
});

it('creates a registered definition and stores a typed native value', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product',
        'key' => 'headline',
        'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Headline']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);
    $value = app(MetafieldValues::class)->set($owner, 'product.headline', 'Hello', SystemActor::Background);

    expect($definition->handle)->toBe('product.headline')
        ->and($value)->toBeInstanceOf(Metafield::class)
        ->and($value->getValue())->toBe('Hello')
        ->and(app(MetafieldReader::class)->definitions(SystemActor::Background))->toHaveCount(1);
});

it('rolls back an entire mixed-validity sync and keeps the first value', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $first = $definitions->create([
        'namespace' => 'product', 'key' => 'headline', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Headline']],
    ], SystemActor::Background);
    $second = $definitions->create([
        'namespace' => 'product', 'key' => 'count', 'type' => 'integer',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Count']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);

    expect(fn () => app(MetafieldValues::class)->sync($owner, [
        ['definitionId' => $first->id, 'value' => 'Valid'],
        ['definitionId' => $second->id, 'value' => 'not-an-integer'],
    ], SystemActor::Background))->toThrow(ValidationException::class);
    expect(Metafield::query()->count())->toBe(0);
});

it('rejects unsupported localized types and unregistered reference targets', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $base = [
        'namespace' => 'product', 'key' => 'invalid', 'type' => 'integer',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Invalid']],
    ];
    expect(fn () => $definitions->create([...$base, 'isTranslatable' => true], SystemActor::Background))
        ->toThrow(ValidationException::class);
    expect(fn () => $definitions->create([...$base, 'type' => 'reference', 'referencedModelType' => 'unregistered'], SystemActor::Background))
        ->toThrow(ValidationException::class);
});

it('distinguishes omitted localized values from explicit null and preserves accepted locale rows', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'caption', 'type' => 'string', 'isTranslatable' => true,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Caption']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);
    $values = app(MetafieldValues::class);
    $original = $values->set($owner, 'product.caption', 'English', SystemActor::Background, 'en');
    $updated = $values->sync($owner, [[
        'definitionId' => $definition->id,
        'translations' => ['bg' => 'Български'],
        'expected_revision' => $original->revision,
    ]], SystemActor::Background)->first();
    expect($updated->translations->pluck('value', 'locale')->sortKeys()->all())->toBe(['bg' => 'Български', 'en' => 'English']);
    expect(fn () => $values->sync($owner, [[
        'definitionId' => $definition->id,
        'translations' => ['en' => null],
        'expected_revision' => $updated->revision,
    ]], SystemActor::Background))->toThrow(ValidationException::class);
    expect($updated->fresh()->translations->pluck('value', 'locale')->sortKeys()->all())->toBe(['bg' => 'Български', 'en' => 'English']);
});

it('requires an explicit granted background capability and rejects unknown mutation keys', function (): void {
    Gate::define('metafields.create', static fn (SystemActor $actor): bool => false);
    expect(fn () => app(MetafieldDefinitions::class)->create([], SystemActor::Background))
        ->toThrow(AuthorizationException::class);

    Gate::define('metafields.write', static fn (SystemActor $actor): bool => true);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);
    expect(fn () => app(MetafieldValues::class)->sync($owner, [['definitionId' => '01900000-0000-7000-8000-000000000001', 'tenant_id' => 'forged']], SystemActor::Background))
        ->toThrow(ValidationException::class);
});

it('archives a definition at the expected revision and permits a new active handle', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $attributes = [
        'namespace' => 'product', 'key' => 'summary', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Summary']],
    ];
    $first = $definitions->create($attributes, SystemActor::Background);
    $archived = $definitions->archive($first, true, $first->revision, SystemActor::Background);
    $replacement = $definitions->create($attributes, SystemActor::Background);
    expect($archived->archived_at)->not->toBeNull()
        ->and($replacement->id)->not->toBe($first->id)
        ->and($replacement->active_handle)->toBe('product.summary');
});

it('validates each heterogeneous item using its registered type and rolls back earlier writes', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $string = $definitions->create([
        'namespace' => 'product', 'key' => 'label', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Label']],
    ], SystemActor::Background);
    $url = $definitions->create([
        'namespace' => 'product', 'key' => 'link', 'type' => 'url',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Link']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);
    expect(fn () => app(MetafieldValues::class)->sync($owner, [
        ['definitionId' => $string->id, 'value' => 'Valid'],
        ['definitionId' => $url->id, 'value' => 'javascript:alert(1)'],
    ], SystemActor::Background))->toThrow(ValidationException::class);
    expect(Metafield::query()->count())->toBe(0);
    $saved = app(MetafieldValues::class)->sync($owner, [
        ['definitionId' => $string->id, 'value' => 'Valid'],
        ['definitionId' => $url->id, 'value' => 'https://example.com'],
    ], SystemActor::Background);
    expect($saved->mapWithKeys(fn (Metafield $field): array => [$field->definition->handle => $field->getValue()])->all())
        ->toBe(['product.label' => 'Valid', 'product.link' => 'https://example.com']);
});

it('preserves definition patches and rejects stale or invalid default changes', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $definition = $definitions->create([
        'namespace' => 'product', 'key' => 'rating', 'type' => 'integer', 'defaultValue' => 5,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Rating', 'hint' => 'Original']],
    ], SystemActor::Background);
    $updated = $definitions->update($definition, [
        'translations' => ['en' => ['hint' => 'Changed']],
    ], $definition->revision, SystemActor::Background);
    expect($updated->translations->first()->title)->toBe('Rating')
        ->and($updated->translations->first()->hint)->toBe('Changed')
        ->and($updated->getSerializableDefaultValue())->toBe(5);
    expect(fn () => $definitions->update($updated, ['validationRules' => ['min:6']], $definition->revision, SystemActor::Background))
        ->toThrow(StaleMetafieldVersionException::class);
    expect(fn () => $definitions->update($updated, ['validationRules' => ['min:6']], $updated->revision, SystemActor::Background))
        ->toThrow(ValidationException::class);
    expect($updated->fresh()->getSerializableDefaultValue())->toBe(5);
});

it('requires registered owner assignments and all required fields in an affected section', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    expect(fn () => $definitions->create([
        'namespace' => 'product', 'key' => 'wrong', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'unknown'],
        'translations' => ['en' => ['title' => 'Wrong']],
    ], SystemActor::Background))->toThrow(ValidationException::class);
    $required = $definitions->create([
        'namespace' => 'product', 'key' => 'required', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general', 'isRequired' => true],
        'translations' => ['en' => ['title' => 'Required']],
    ], SystemActor::Background);
    $optional = $definitions->create([
        'namespace' => 'product', 'key' => 'optional', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Optional']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);
    expect(fn () => app(MetafieldValues::class)->sync($owner, [['definitionId' => $optional->id, 'value' => 'Optional']], SystemActor::Background))
        ->toThrow(ValidationException::class);
    expect(Metafield::query()->count())->toBe(0);
    app(MetafieldValues::class)->sync($owner, [['definitionId' => $required->id, 'value' => 'Present']], SystemActor::Background);
    expect(app(MetafieldValues::class)->set($owner, 'product.optional', 'Optional', SystemActor::Background)->getValue())->toBe('Optional');
});

it('authorizes every reference and rejects missing targets before persistence', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'related', 'type' => 'reference', 'referencedModelType' => 'products',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Related']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $target = TestMetafieldOwner::query()->create(['name' => 'Target']);
    expect($definition->referenced_model_type)->toBe('products');
    expect(fn () => app(MetafieldValues::class)->set($owner, 'product.related', (string) $target->id, SystemActor::Background))
        ->toThrow(AuthorizationException::class);
    expect(Metafield::query()->count())->toBe(0);
    config(['nvl-metafields.authorization.reference_ability' => 'metafields.reference']);
    Gate::define('metafields.reference', static fn (SystemActor $actor): bool => false);
    expect(fn () => app(MetafieldValues::class)->set($owner, 'product.related', (string) $target->id, SystemActor::Background))
        ->toThrow(AuthorizationException::class);
    Gate::define('metafields.reference', static fn (SystemActor $actor): bool => true);
    expect(app(MetafieldValues::class)->set($owner, 'product.related', (string) $target->id, SystemActor::Background)->referenced_id)->toBe((string) $target->id);
    expect(fn () => app(MetafieldValues::class)->set($owner, 'product.related', '999999', SystemActor::Background))
        ->toThrow(ValidationException::class);
});

it('requires explicit cascade when deleting a definition with live owner values', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $definition = $definitions->create([
        'namespace' => 'product', 'key' => 'tagline', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Tagline']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    app(MetafieldValues::class)->set($owner, 'product.tagline', 'Live', SystemActor::Background);
    expect(fn () => $definitions->delete($definition, $definition->revision, SystemActor::Background))
        ->toThrow(ValidationException::class);
    expect($definitions->delete($definition, $definition->revision, SystemActor::Background, true))->toBeTrue()
        ->and(Metafield::query()->count())->toBe(0)
        ->and(MetafieldDefinition::query()->count())->toBe(0);
});

it('patches a reference definition without dropping its registered target alias', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $definition = $definitions->create([
        'namespace' => 'product', 'key' => 'related', 'type' => 'reference', 'referencedModelType' => 'products',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Related']],
    ], SystemActor::Background);
    $updated = $definitions->update($definition, ['translations' => ['en' => ['hint' => 'Select a product']]], $definition->revision, SystemActor::Background);
    expect($updated->referenced_model_type)->toBe('products')
        ->and($updated->translations->first()->hint)->toBe('Select a product');
});

it('rejects invalid localized defaults before creating the definition', function (): void {
    expect(fn () => app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'caption', 'type' => 'string', 'isTranslatable' => true,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Caption', 'defaultValue' => ['not', 'a', 'string']]],
    ], SystemActor::Background))->toThrow(ValidationException::class);
    expect(MetafieldDefinition::query()->count())->toBe(0);
});

it('patches and replaces localized values while advancing revisions', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'caption', 'type' => 'string', 'isTranslatable' => true,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Caption']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $values = app(MetafieldValues::class);
    $first = $values->set($owner, 'product.caption', 'English', SystemActor::Background, 'en');
    $patched = $values->sync($owner, [[
        'definitionId' => $definition->id, 'translations' => ['bg' => 'Български'],
        'expected_revision' => $first->revision, 'translation_mode' => TranslationSyncMode::Patch,
    ]], SystemActor::Background)->first();
    expect($patched->revision)->toBe($first->revision + 1)
        ->and($patched->translations)->toHaveCount(2);
    $replaced = $values->sync($owner, [[
        'definitionId' => $definition->id, 'translations' => ['en' => 'Updated'],
        'expected_revision' => $patched->revision, 'translation_mode' => TranslationSyncMode::Replace,
    ]], SystemActor::Background)->first();
    expect($replaced->revision)->toBe($patched->revision + 1)
        ->and($replaced->translations->pluck('value', 'locale')->all())->toBe(['en' => 'Updated']);
});

it('keeps a soft-deleted locale as history when it is patched again', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'caption', 'type' => 'string', 'isTranslatable' => true,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Caption']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $values = app(MetafieldValues::class);
    $first = $values->set($owner, 'product.caption', 'English', SystemActor::Background, 'en');
    $sync = static fn (array $translations, int $revision, TranslationSyncMode $mode): Metafield => $values->sync($owner, [[
        'definitionId' => $definition->id, 'translations' => $translations, 'expected_revision' => $revision, 'translation_mode' => $mode,
    ]], SystemActor::Background)->first();
    $patched = $sync(['bg' => 'Първо'], $first->revision, TranslationSyncMode::Patch);
    $replaced = $sync(['en' => 'Updated'], $patched->revision, TranslationSyncMode::Replace);
    $restored = $sync(['bg' => 'Второ'], $replaced->revision, TranslationSyncMode::Patch);
    $bg = DB::table($restored->translations()->getRelated()->getTable())->where('metafield_id', $restored->id)->where('locale', 'bg');

    expect($restored->translations->pluck('value', 'locale')->sortKeys()->all())->toBe(['bg' => 'Второ', 'en' => 'Updated'])
        ->and((clone $bg)->whereNull('deleted_at')->pluck('value')->all())->toBe(['Второ'])
        ->and((clone $bg)->whereNotNull('deleted_at')->pluck('value')->all())->toBe(['Първо']);
});

it('clears and restores values with explicit revisions', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'label', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Label']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $values = app(MetafieldValues::class);
    $first = $values->set($owner, 'product.label', 'First', SystemActor::Background);
    expect($first->revision)->toBe(1)
        ->and($values->delete($owner, $definition, $first->revision, SystemActor::Background))->toBeTrue()
        ->and(Metafield::query()->count())->toBe(0);
    $restored = $values->set($owner, 'product.label', 'Second', SystemActor::Background);
    expect($restored->id)->toBe($first->id)
        ->and($restored->getValue())->toBe('Second');
});

it('returns native field models only after explicit owner read authorization', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'label', 'type' => 'string', 'defaultValue' => 'Fallback',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Label']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    expect(fn () => app(MetafieldReader::class)->forOwner($owner, SystemActor::Background))
        ->toThrow(AuthorizationException::class);
    config(['nvl-metafields.authorization.owner_ability' => 'metafields.owner']);
    Gate::define('metafields.owner', static fn (SystemActor $actor): bool => true);
    $fields = app(MetafieldReader::class)->forOwner($owner, SystemActor::Background);
    expect($fields)->toHaveCount(1)
        ->and($fields->first()['definition']->id)->toBe($definition->id)
        ->and($fields->first()['value'])->toBeNull();
    $archived = app(MetafieldDefinitions::class)->archive($definition, true, $definition->revision, SystemActor::Background);
    expect($archived->archived_at)->not->toBeNull()
        ->and(app(MetafieldReader::class)->forOwner($owner, SystemActor::Background))->toHaveCount(0);
});

it('reloads the persisted actor through its canonical model and rejects mutated identity', function (): void {
    Gate::define('metafields.read', static fn (TestMetafieldActor $current): bool => $current->name === 'Persisted');
    $actor = TestMetafieldActor::query()->create(['name' => 'Persisted']);
    $other = TestMetafieldActor::query()->create(['name' => 'Other']);
    $actor->name = 'Forged';
    expect(app(MetafieldReader::class)->definitions($actor))->toHaveCount(0);
    $actor->setTable('test_metafield_owners');
    expect(fn () => app(MetafieldReader::class)->definitions($actor))
        ->toThrow(AuthorizationException::class);
    $actor->setTable('test_metafield_actors');
    $actor->setConnection('other');
    expect(fn () => app(MetafieldReader::class)->definitions($actor))
        ->toThrow(AuthorizationException::class);
    $actor->setConnection(null);
    $actor->useKeyColumn('name');
    expect(fn () => app(MetafieldReader::class)->definitions($actor))
        ->toThrow(AuthorizationException::class);
    $actor->useKeyColumn('id');
    $actor->id = $other->id;
    expect(fn () => app(MetafieldReader::class)->definitions($actor))
        ->toThrow(AuthorizationException::class);
});

it('rejects explicit null for required definition fields instead of treating it as omission', function (string $field): void {
    $definitions = app(MetafieldDefinitions::class);
    $definition = $definitions->create([
        'namespace' => 'product', 'key' => 'required-null', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Retained title']],
    ], SystemActor::Background);

    expect(fn () => $definitions->update($definition, [$field => null], $definition->revision, SystemActor::Background))
        ->toThrow(ValidationException::class);
    expect($definition->fresh()->revision)->toBe($definition->revision);
})->with(['namespace', 'key', 'type', 'isTranslatable']);

it('normalizes accepted clear flags and revision values before applying a value sync', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $definition = $definitions->create([
        'namespace' => 'product', 'key' => 'clear-normalized', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Clear value']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);
    $values = app(MetafieldValues::class);
    $value = $values->set($owner, $definition->handle, 'Stored value', SystemActor::Background);

    $result = $values->sync($owner, [[
        'definitionId' => $definition->id,
        'clear' => '1',
        'expected_revision' => (string) $value->revision,
    ]], SystemActor::Background);

    expect($result)->toBeEmpty()
        ->and(Metafield::query()->whereKey($value->id)->exists())->toBeFalse();
});

it('requires owner authority for every value operation despite a granted coarse capability', function (string $operation): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'protected', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Protected']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $values = app(MetafieldValues::class);
    $value = $values->set($owner, $definition->handle, 'Retained', SystemActor::Background);
    Gate::define('metafields.owner', static fn (SystemActor $actor): bool => false);

    expect(fn () => match ($operation) {
        'sync' => $values->sync($owner, [['definitionId' => $definition->id, 'value' => 'Changed', 'expected_revision' => $value->revision]], SystemActor::Background),
        'set' => $values->set($owner, $definition->handle, 'Changed', SystemActor::Background, expectedRevision: $value->revision),
        'delete' => $values->delete($owner, $definition, $value->revision, SystemActor::Background),
    })->toThrow(AuthorizationException::class);
    expect($value->fresh()->getValue())->toBe('Retained')
        ->and($value->fresh()->revision)->toBe($value->revision);
})->with(['sync', 'set', 'delete']);

it('requires the delete capability when a sync clears a value', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'protected-clear', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Protected']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $value = app(MetafieldValues::class)->set($owner, $definition->handle, 'Retained', SystemActor::Background);
    Gate::define('metafields.owner', static fn (SystemActor $actor, string $ability): bool => $ability === MetafieldAbility::MutateOwner->value);

    expect(fn () => app(MetafieldValues::class)->sync($owner, [[
        'definitionId' => $definition->id, 'clear' => true, 'expected_revision' => $value->revision,
    ]], SystemActor::Background))->toThrow(AuthorizationException::class);
    expect($value->fresh())->not->toBeNull();
});

it('authorizes set before revealing missing handles or locale requirements', function (bool $denyOwner, string $handle): void {
    app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'localized', 'type' => 'string', 'isTranslatable' => true,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Localized']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    Gate::define($denyOwner ? 'metafields.owner' : 'metafields.write', static fn (SystemActor $actor): bool => false);

    expect(fn () => app(MetafieldValues::class)->set($owner, $handle, 'Value', SystemActor::Background))
        ->toThrow(AuthorizationException::class);
})->with([false, true])->with(['product.missing', 'product.localized']);

it('rejects omitted and conflicting mutations without changing an existing value', function (array $mutation): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'unambiguous', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Unambiguous']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $values = app(MetafieldValues::class);
    $value = $values->set($owner, $definition->handle, 'Retained', SystemActor::Background);

    expect(fn () => $values->sync($owner, [[
        ...$mutation, 'definitionId' => $definition->id, 'expected_revision' => $value->revision,
    ]], SystemActor::Background))->toThrow(ValidationException::class);
    expect($value->fresh()->getValue())->toBe('Retained')
        ->and($value->fresh()->revision)->toBe($value->revision);
})->with([
    'omitted' => [[]],
    'false clear alone' => [['clear' => false]],
    'null translations for neutral field' => [['translations' => null]],
    'clear and value' => [['clear' => true, 'value' => 'Discarded']],
    'clear and translations' => [['clear' => true, 'translations' => ['en' => 'Discarded']]],
    'two value channels' => [['value' => 'Changed', 'translations' => null]],
    'neutral translation mode' => [['value' => 'Changed', 'translation_mode' => TranslationSyncMode::Replace]],
]);

it('authorizes only canonical owner facts once for a single owner read', function (): void {
    $owner = TestMetafieldOwner::query()->create(['name' => 'Persisted']);
    $owner->name = 'Forged';
    $owner->setRelation('forged', collect(['privileged']));
    $calls = 0;
    DB::enableQueryLog();
    Gate::define('metafields.owner', function (SystemActor $actor, string $ability, TestMetafieldOwner $current) use (&$calls): bool {
        $calls++;

        return $current->name === 'Persisted' && $current->getRelations() === [];
    });

    expect(app(MetafieldReader::class)->forOwner($owner, SystemActor::Background))->toBeEmpty()
        ->and($calls)->toBe(1)
        ->and(collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains($query['query'], 'test_metafield_owners')))->toHaveCount(1);
    DB::disableQueryLog();
});

it('accepts explicit null for an optional neutral value with an expected revision', function (): void {
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'nullable', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Nullable']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $values = app(MetafieldValues::class);
    $value = $values->set($owner, $definition->handle, 'Original', SystemActor::Background);
    $updated = $values->set($owner, $definition->handle, null, SystemActor::Background, expectedRevision: $value->revision);

    expect($updated->getValue())->toBeNull()
        ->and($updated->revision)->toBe($value->revision + 1)
        ->and($updated->fresh())->not->toBeNull();
});

it('rejects caller-substituted owner identities', function (string $mutation): void {
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $other = TestMetafieldOwner::query()->create(['name' => 'Other']);
    match ($mutation) {
        'table' => $owner->setTable('test_metafield_actors'),
        'key' => $owner->id = $other->id,
        'unpersisted' => $owner->exists = false,
        'connection' => $owner->setConnection('missing-connection'),
    };
    Gate::define('metafields.owner', static fn (SystemActor $actor): bool => true);

    expect(fn () => app(MetafieldReader::class)->forOwner($owner, SystemActor::Background))
        ->toThrow(OwnershipViolation::class);
})->with(['table', 'key', 'unpersisted', 'connection']);

it('rejects a substituted actor key type', function (): void {
    $actor = TestMetafieldActor::query()->create(['name' => 'Actor']);
    $actor->setKeyType('string');
    Gate::define('metafields.read', static fn (TestMetafieldActor $actor): bool => true);

    expect(fn () => app(MetafieldReader::class)->definitions($actor))->toThrow(AuthorizationException::class);
});

it('authorizes locked canonical owners and rolls back earlier writes when a later clear is denied', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $first = $definitions->create([
        'namespace' => 'product', 'key' => 'first', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'First']],
    ], SystemActor::Background);
    $second = $definitions->create([
        'namespace' => 'product', 'key' => 'second', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Second']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Persisted']);
    $values = app(MetafieldValues::class);
    $firstValue = $values->set($owner, $first->handle, 'First value', SystemActor::Background);
    $secondValue = $values->set($owner, $second->handle, 'Second value', SystemActor::Background);
    $owner->name = 'Forged';
    $owner->setRelation('forged', collect());
    $capabilities = [];
    Gate::define('metafields.owner', function (SystemActor $actor, string $ability, TestMetafieldOwner $current, ?MetafieldDefinition $definition = null) use (&$capabilities, $second): bool {
        $capabilities[] = $ability;
        expect($current->name)->toBe('Persisted')
            ->and($current->getRelations())->toBe([])
            ->and($current->getConnection()->transactionLevel())->toBeGreaterThan(1);
        if ($ability === MetafieldAbility::DeleteOwnerValue->value) {
            expect($definition->id)->toBe($second->id);

            return false;
        }

        return true;
    });

    expect(fn () => $values->sync($owner, [
        ['definitionId' => $first->id, 'value' => 'Changed', 'expected_revision' => $firstValue->revision],
        ['definitionId' => $second->id, 'clear' => true, 'expected_revision' => $secondValue->revision],
    ], SystemActor::Background))->toThrow(AuthorizationException::class);
    expect($capabilities)->toBe([MetafieldAbility::MutateOwner->value, MetafieldAbility::DeleteOwnerValue->value])
        ->and($firstValue->fresh()->getValue())->toBe('First value')
        ->and($firstValue->fresh()->revision)->toBe($firstValue->revision)
        ->and($secondValue->fresh()->getValue())->toBe('Second value');
});

it('round trips accepted structured values and defaults larger than 64 KiB', function (bool $localized): void {
    $payload = ['body' => str_repeat('x', 70_000)];
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'large', 'type' => 'json', 'isTranslatable' => $localized,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        ...($localized ? [] : ['defaultValue' => $payload]),
        'translations' => ['en' => ['title' => 'Large payload', ...($localized ? ['defaultValue' => $payload] : [])]],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Product']);
    $value = app(MetafieldValues::class)->set($owner, 'product.large', $payload, SystemActor::Background, $localized ? 'en' : null);

    expect($value->fresh()->getValue($localized ? 'en' : null))->toBe($payload)
        ->and($definition->fresh()->getDefaultValue($localized ? 'en' : null))->toBe($payload);

})->with(['base' => false, 'localized' => true]);

it('rejects live definition identity and owner reassignment', function (): void {
    config(['nvl-metafields.owners.softproducts' => ['model' => BatchSoftDeletingMetafieldOwner::class, 'label' => 'Soft products', 'sections' => ['general']]]);
    $definitions = app(MetafieldDefinitions::class);
    $definition = $definitions->create([
        'namespace' => 'product', 'key' => 'identity', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Identity']],
    ], SystemActor::Background);
    $renamed = $definitions->update($definition, ['key' => 'renamed'], $definition->revision, SystemActor::Background);
    expect($renamed->handle)->toBe('product.renamed');
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $value = app(MetafieldValues::class)->set($owner, 'product.renamed', 'Live', SystemActor::Background);

    foreach ([
        'namespace' => ['namespace' => 'order'],
        'key' => ['key' => 'moved'],
        'assignment.ownerType' => ['assignment' => ['ownerType' => 'softproducts', 'section' => 'general']],
    ] as $field => $patch) {
        try {
            $definitions->update($renamed, $patch, $renamed->revision, SystemActor::Background);
            $this->fail("The {$field} change was accepted.");
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey($field);
        }
    }

    $patched = $definitions->update($renamed, [
        'translations' => ['en' => ['hint' => 'Kept']],
        'assignment' => ['ownerType' => 'products', 'section' => 'general', 'displayOrder' => 3],
    ], $renamed->revision, SystemActor::Background);
    expect($patched->handle)->toBe('product.renamed')
        ->and($patched->assignments->pluck('owner_type')->all())->toBe(['products'])
        ->and(app(MetafieldValues::class)->set($owner, 'product.renamed', 'Still live', SystemActor::Background, expectedRevision: $value->revision)->getValue())->toBe('Still live');
});

it('round trips required references through set and sync', function (): void {
    config(['nvl-metafields.authorization.reference_ability' => 'metafields.reference']);
    Gate::define('metafields.reference', static fn (SystemActor $actor): bool => true);
    Gate::define('metafields.owner', static fn (SystemActor $actor): bool => true);
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'required_related', 'type' => 'reference', 'referencedModelType' => 'products', 'isRequired' => true,
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Required related']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $first = TestMetafieldOwner::query()->create(['name' => 'First']);
    $second = TestMetafieldOwner::query()->create(['name' => 'Second']);
    $values = app(MetafieldValues::class);

    $set = $values->set($owner, 'product.required_related', $first->id, SystemActor::Background);
    expect($set->referenced_id)->toBe((string) $first->id)
        ->and($set->fresh()->referenced_id)->toBe((string) $first->id);

    $synced = $values->sync($owner, [
        ['definitionId' => $definition->id, 'value' => '  '.$second->id.' ', 'expected_revision' => $set->revision],
    ], SystemActor::Background)->sole();
    expect($synced->referenced_id)->toBe((string) $second->id)
        ->and(app(MetafieldReader::class)->forOwner($owner, SystemActor::Background)->sole()['value'])->not->toBeNull();
});

it('accepts definitions for a planned owner but rejects every value write until it is live', function (): void {
    config(['nvl-metafields.owners.products.runtime_status' => 'planned']);
    $definition = app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'planned', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Planned']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $values = app(MetafieldValues::class);

    expect(fn () => $values->set($owner, 'product.planned', 'Value', SystemActor::Background))
        ->toThrow(InvalidMetafieldMutationException::class, 'planned')
        ->and(fn () => $values->sync($owner, [['definitionId' => $definition->id, 'value' => 'Value']], SystemActor::Background))
        ->toThrow(InvalidMetafieldMutationException::class, 'planned')
        ->and(Metafield::query()->count())->toBe(0);

    config(['nvl-metafields.owners.products.runtime_status' => 'live']);
    $stored = $values->set($owner, 'product.planned', 'Value', SystemActor::Background);
    config(['nvl-metafields.owners.products.runtime_status' => 'planned']);

    expect(fn () => $values->delete($owner, $definition, $stored->revision, SystemActor::Background))
        ->toThrow(InvalidMetafieldMutationException::class, 'planned')
        ->and(Metafield::query()->sole()->trashed())->toBeFalse();
});

it('names the registered owner alias, never the model class, in set and sync events', function (): void {
    app(MetafieldDefinitions::class)->create([
        'namespace' => 'product', 'key' => 'headline', 'type' => 'string',
        'assignment' => ['ownerType' => 'products', 'section' => 'general'],
        'translations' => ['en' => ['title' => 'Headline']],
    ], SystemActor::Background);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);
    $types = [];
    Event::listen(MetafieldSet::class, static function (MetafieldSet $event) use (&$types): void {
        $types['set'] = $event->ownerType;
    });
    Event::listen(MetafieldsSynced::class, static function (MetafieldsSynced $event) use (&$types): void {
        $types['synced'] = $event->ownerType;
    });

    app(MetafieldValues::class)->set($owner, 'product.headline', 'Hello', SystemActor::Background);

    expect($types)->toBe(['synced' => 'products', 'set' => 'products']);
});

it('rejects an unsupported locale for a single owner read as batch reads do', function (): void {
    Gate::define('metafields.owner', static fn (SystemActor $actor): bool => true);
    $owner = TestMetafieldOwner::query()->create(['name' => 'Owner']);

    expect(app(MetafieldReader::class)->forOwner($owner, SystemActor::Background, 'bg'))->toHaveCount(0)
        ->and(fn () => app(MetafieldReader::class)->forOwner($owner, SystemActor::Background, 'xx'))
        ->toThrow(InvalidLocaleException::class);
});

it('keeps stored assignment settings that an assignment update omits', function (): void {
    $definitions = app(MetafieldDefinitions::class);
    $definition = $definitions->create([
        'namespace' => 'product', 'key' => 'configured', 'type' => 'string',
        'assignment' => [
            'ownerType' => 'products', 'section' => 'general', 'displayOrder' => 7, 'isRequired' => true,
            'isActive' => false, 'uiConfig' => ['widget' => 'textarea'], 'ownerScopes' => ['digital'],
        ],
        'translations' => ['en' => ['title' => 'Configured']],
    ], SystemActor::Background);

    $updated = $definitions->update($definition, ['assignment' => ['ownerType' => 'products', 'section' => 'general', 'displayOrder' => 3]], $definition->revision, SystemActor::Background);
    $assignment = $updated->assignments->sole();

    expect($assignment->display_order)->toBe(3)
        ->and($assignment->is_required)->toBeTrue()
        ->and($assignment->is_active)->toBeFalse()
        ->and($assignment->ui_config)->toBe(['widget' => 'textarea'])
        ->and($assignment->owner_scopes)->toBe(['digital']);
});
