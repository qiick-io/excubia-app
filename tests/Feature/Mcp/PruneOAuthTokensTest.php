<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/** A full CHAR(80) id: PostgreSQL returns a shorter one padded with spaces. */
function oauthId(string $name): string
{
    return str_pad($name, 80, '0');
}

function storeOAuthAccessToken(string $id, int $expiredDaysAgo, bool $isRevoked = false): void
{
    DB::table('oauth_access_tokens')->insert(['id' => oauthId($id), 'client_id' => (string) Str::uuid7(), 'revoked' => $isRevoked, 'expires_at' => now()->subDays($expiredDaysAgo)]);
}

function storeOAuthRefreshToken(string $id, string $accessTokenId, int $expiredDaysAgo, bool $isRevoked = false): void
{
    DB::table('oauth_refresh_tokens')->insert(['id' => oauthId($id), 'access_token_id' => oauthId($accessTokenId), 'revoked' => $isRevoked, 'expires_at' => now()->subDays($expiredDaysAgo)]);
}

/** 1,100 expired access tokens: two full batches and a rest. */
function storeOAuthBacklog(): void
{
    $clientId = (string) Str::uuid7();

    foreach (array_chunk(range(1, 1100), 100) as $numbers) {
        DB::table('oauth_access_tokens')->insert(array_map(fn (int $number): array => [
            'id' => "token-{$number}", 'client_id' => $clientId, 'revoked' => false, 'expires_at' => now()->subDays(31),
        ], $numbers));
    }
}

it('deletes oauth rows more than 30 days after they expire and keeps live ones and what reuse detection needs', function (): void {
    storeOAuthAccessToken('old', 61);
    storeOAuthRefreshToken('old-refresh', 'old', 31);
    storeOAuthAccessToken('recent', 29);
    // In use: not revoked and not expired.
    storeOAuthAccessToken('live', -1);
    storeOAuthRefreshToken('live-refresh', 'live', -30);
    // Rotated: the refresh token is revoked, but still valid by date.
    storeOAuthAccessToken('rotated', 40, isRevoked: true);
    storeOAuthRefreshToken('rotated-refresh', 'rotated', -5, isRevoked: true);
    foreach (['old-code' => 31, 'recent-code' => 29, 'live-code' => -1] as $id => $days) {
        DB::table('oauth_auth_codes')->insert(['id' => oauthId($id), 'user_id' => 1, 'client_id' => (string) Str::uuid7(), 'revoked' => false, 'expires_at' => now()->subDays($days)]);
    }

    $this->artisan('excubia:prune-oauth-tokens --dry-run')
        ->expectsOutput('Would prune 1 refresh tokens, 1 access tokens, 1 authorization codes.')->assertSuccessful();
    expect(DB::table('oauth_access_tokens')->count())->toBe(4);

    $this->artisan('excubia:prune-oauth-tokens')
        ->expectsOutput('Pruned 1 refresh tokens, 1 access tokens, 1 authorization codes.')->assertSuccessful();

    expect(DB::table('oauth_access_tokens')->orderBy('id')->pluck('id')->all())->toBe(array_map(oauthId(...), ['live', 'recent', 'rotated']))
        ->and(DB::table('oauth_refresh_tokens')->orderBy('id')->pluck('id')->all())->toBe(array_map(oauthId(...), ['live-refresh', 'rotated-refresh']))
        ->and(DB::table('oauth_auth_codes')->orderBy('id')->pluck('id')->all())->toBe(array_map(oauthId(...), ['live-code', 'recent-code']));
});

it('keeps the tokens issued with a longer lifetime after the lifetime is lowered', function (): void {
    // Issued 100 days ago with 365 days, rotated since. The setting is back to 30.
    config(['mcp-oauth.refresh_token_ttl_days' => '30']);
    storeOAuthAccessToken('long', 100, isRevoked: true);
    storeOAuthRefreshToken('long-refresh', 'long', -265, isRevoked: true);

    $this->artisan('excubia:prune-oauth-tokens')->assertSuccessful();

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => oauthId('long')]);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => oauthId('long-refresh')]);
});

it('deletes a large backlog in short transactions', function (): void {
    storeOAuthBacklog();
    $transactionCount = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactionCount): void {
        $transactionCount++;
    });

    $this->artisan('excubia:prune-oauth-tokens')->assertSuccessful();

    // 500, 500 and 100 rows.
    expect(DB::table('oauth_access_tokens')->count())->toBe(0)
        ->and($transactionCount)->toBe(3);
});

it('deletes by primary key on MySQL instead of a full scan', function (): void {
    storeOAuthBacklog();
    // MySQL picks a full scan for a long id list only with some table statistics. With this little
    // memory for the range plan it always does, so a delete by id list fails here every time.
    DB::statement('SET SESSION range_optimizer_max_mem_size = 10000');
    $deletes = [];
    DB::listen(function (QueryExecuted $query) use (&$deletes): void {
        if (str_starts_with($query->sql, 'delete from `oauth_access_tokens`')) {
            $deletes[] = $query;
        }
    });

    try {
        $this->artisan('excubia:prune-oauth-tokens')->assertSuccessful();

        $plan = DB::selectOne("explain {$deletes[0]->sql}", $deletes[0]->bindings);
        expect($plan->type)->toBe('range')->and($plan->key)->toBe('PRIMARY');
    } finally {
        DB::statement('SET SESSION range_optimizer_max_mem_size = DEFAULT');
    }
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'Needs the optimizer of MySQL.');

it('lets another connection store a token before the deletes commit', function (): void {
    storeOAuthBacklog();
    // The test's own transaction keeps every lock of the deletes until it ends.
    $this->artisan('excubia:prune-oauth-tokens')->assertSuccessful();

    config(['database.connections.second' => config('database.connections.'.DB::getDefaultConnection())]);
    $second = DB::connection('second');

    try {
        $second->statement(DB::getDriverName() === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
        $second->beginTransaction();
        $isStored = $second->table('oauth_access_tokens')->insert(['id' => oauthId('new'), 'client_id' => (string) Str::uuid7(), 'revoked' => false, 'expires_at' => now()->addHour()]);
        expect($isStored)->toBeTrue();
    } finally {
        $second->rollBack();
        DB::purge('second');
    }
})->skip(fn (): bool => ! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true), 'Needs a server database with row locks.');

it('schedules the oauth token prune daily on one server', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'excubia:prune-oauth-tokens'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *')
        ->and($events->first()->onOneServer)->toBeTrue()
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});
