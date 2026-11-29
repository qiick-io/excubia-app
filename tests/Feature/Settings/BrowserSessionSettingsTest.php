<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia as Assert;

it('lists usable sessions owned by the viewer and identifies the current browser', function () {
    $user = User::factory()->create();
    $register = app(RegisterBrowserSessionAction::class);
    $current = $register->execute($user->id, Date::now(), '2001:db8::1', 'Firefox/1 Linux', false);
    $register->execute($user->id, Date::now()->subDays(2), null, null, true);
    $register->execute(User::factory()->create()->id, Date::now(), null, null, false);

    $this->actingAs($user)->withSession([BrowserSession::SESSION_KEY => $current->public_id])
        ->get(route('browser-sessions.index'))->assertInertia(fn (Assert $page) => $page
        ->component('settings/browser-sessions')
        ->where('isRecentlyConfirmed', false)
        ->has('browserSessions.data', 1)
        ->where('browserSessions.data.0.public_id', $current->public_id)
        ->where('browserSessions.data.0.is_current', true)
        ->where('browserSessions.data.0.ip_address', '2001:db8::1')
        ->where('browserSessions.data.0.device', 'Firefox · Linux'));
});

it('requires recent confirmation and confines single and bulk termination to the viewer', function () {
    $user = User::factory()->create();
    $register = app(RegisterBrowserSessionAction::class);
    $current = $register->execute($user->id, Date::now(), null, null, false);
    $other = $register->execute($user->id, Date::now(), null, null, true);
    $unrelated = $register->execute(User::factory()->create()->id, Date::now(), null, null, false);
    $this->actingAs($user)->withSession([BrowserSession::SESSION_KEY => $current->public_id]);

    $this->delete(route('browser-sessions.destroy', $other->public_id))->assertForbidden();
    $this->get(route('browser-sessions.confirm'))->assertRedirect(route('password.confirm'));
    $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect(route('browser-sessions.confirm'));
    $this->get(route('browser-sessions.confirm'))->assertRedirect(route('browser-sessions.index'));
    $this->delete(route('browser-sessions.destroy', $unrelated->public_id))->assertNotFound();
    $this->delete(route('browser-sessions.destroy', $other->public_id))->assertRedirect();

    expect(BrowserSession::query()->usable()->pluck('public_id')->all())->toEqualCanonicalizing([$current->public_id, $unrelated->public_id]);
    $this->delete(route('browser-sessions.destroy'))->assertRedirect(route('login'));
    $this->assertGuest();
    expect(BrowserSession::query()->usable()->pluck('public_id')->all())->toBe([$unrelated->public_id]);
});
