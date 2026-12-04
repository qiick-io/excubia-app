<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\Principal;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\TokenCodec;

afterEach(function (): void {
    // Let RefreshDatabase recreate the shared test schema after the fixture's committed writes.
    RefreshDatabaseState::$migrated = false;
});

it('upgrades the deployed schema while retaining credentials and enforcing principal tenancy', function (): void {
    $applicationMigrations = database_path('migrations');
    $migrator = app(Migrator::class);
    $deployedMigrations = array_filter(
        $migrator->getMigrationFiles([...$migrator->paths(), $applicationMigrations]),
        static fn (string $migration): bool => $migration < '2026_12_04_000000',
        ARRAY_FILTER_USE_KEY,
    );

    $this->artisan('migrate:fresh', ['--realpath' => true, '--path' => array_values($deployedMigrations)])
        ->assertSuccessful();

    expect(array_column(Schema::getColumns('principals'), 'nullable', 'name')['organisation_id'])->toBeFalse();

    $codec = app(TokenCodec::class);
    $previous = $codec->issue();
    $current = $codec->reissueForPrefix($previous->keyPrefix);
    $apiKey = ApiKey::factory()->create([
        'key_prefix' => $current->keyPrefix,
        'key_hash' => $current->keyHash,
        'token_version' => $current->tokenVersion,
        'previous_key_prefix' => $previous->keyPrefix,
        'previous_key_hash' => $previous->keyHash,
        'previous_key_valid_until' => now()->addHour(),
    ])->refresh();
    $principal = $apiKey->ownerPrincipal;

    $this->artisan('migrate')->assertSuccessful();
    $this->artisan('access:check')->assertSuccessful();
    $this->artisan('api-keys:check')->assertSuccessful();

    expect(array_column(Schema::getColumns('principals'), 'nullable', 'name')['organisation_id'])->toBeTrue()
        ->and($apiKey->fresh()->getRawOriginal())->toEqual($apiKey->getRawOriginal())
        ->and($principal->fresh()->getRawOriginal())->toEqual($principal->getRawOriginal());

    expect(fn () => DB::transaction(fn () => Principal::query()
        ->whereKey($principal->getKey())->update(['organisation_id' => null])))
        ->toThrow(QueryException::class);
});
