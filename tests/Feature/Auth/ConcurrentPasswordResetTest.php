<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

it('answers the second of two simultaneous reset requests like any other', function (bool $isJson): void {
    Notification::fake();
    Exceptions::fake();
    $user = User::factory()->create();
    $request = fn (string $email) => $isJson
        ? $this->postJson(route('password.email'), ['email' => $email])
        : $this->from(route('password.request'))->post(route('password.email'), ['email' => $email]);

    $unknown = $request('nobody@example.test');
    $unknownStatus = session('status');
    session()->forget('status');

    // The first request stores its token between this one's delete and insert.
    DB::listen(function (QueryExecuted $query) use ($user): void {
        if (str_starts_with($query->sql, 'delete from') && str_contains($query->sql, 'password_reset_tokens')) {
            DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'first', 'created_at' => now()]);
        }
    });
    $second = $request($user->email);

    expect($second->status())->toBe($unknown->status())
        ->and($second->getContent())->toBe($unknown->getContent())
        ->and(session('status'))->toBe($unknownStatus)
        ->and(session('errors'))->toBeNull();
    Notification::assertNotSentTo($user, ResetPasswordNotification::class);
    Exceptions::assertNothingReported();
})->with(['form' => false, 'JSON' => true]);
