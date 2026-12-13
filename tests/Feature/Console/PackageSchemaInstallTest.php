<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\Principal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\ApiKeys\TokenCodecService;

it('installs a package-compatible schema for rotated credentials with enforced principal tenancy', function (): void {
    $this->artisan('access:check')->assertSuccessful();
    $this->artisan('api-keys:check')->assertSuccessful();

    expect(array_column(Schema::getColumns('principals'), 'nullable', 'name')['organisation_id'])->toBeTrue();

    $codec = app(TokenCodecService::class);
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

    expect($apiKey->key_hash)->toBe($current->keyHash)
        ->and($apiKey->previous_key_hash)->toBe($previous->keyHash)
        ->and($apiKey->ownerPrincipal->organisation_id)->not->toBeNull();

    expect(fn () => DB::transaction(fn () => Principal::query()
        ->whereKey($apiKey->owner_principal_id)->update(['organisation_id' => null])))
        ->toThrow(QueryException::class);
});
