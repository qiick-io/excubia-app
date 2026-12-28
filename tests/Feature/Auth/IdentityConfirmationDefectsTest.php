<?php

declare(strict_types=1);

use App\Actions\SaveRoleAction;
use App\Actions\SyncUserRolesAction;
use App\Enums\RoleEnum;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\BrowserSession;
use App\Models\Role;
use App\Models\User;
use App\Services\StepUp\StepUpActionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

const PROOF_HEADER = RequireIdentityConfirmationMiddleware::PROOF;

/** @param array<string, mixed> $draft */
function confirmedRequest(TestCase $test, string $method, string $url, array $draft = [], ?string $from = null): TestResponse
{
    $context = $test->json($method, $url, $draft)->assertStatus(423)->json('context');
    $headers = [PROOF_HEADER => identityProof($test, $context)['proof']];

    return $from === null ? $test->json($method, $url, $draft, $headers) : $test->from($from)->{strtolower($method)}($url, $draft, $headers);
}

it('returns a back redirect without a Referer to the confirmed page, never to the confirmation page', function () {
    signInForConfirmation($this, User::factory()->create());
    $security = route('security.edit');

    $this->get($security)->assertRedirect(route('password.confirm'));
    $this->get(route('password.confirm'))->assertOk();
    identityProof($this, 'recent');
    // Inertia visits are XHR, which Laravel does not record as the previous URL.
    $this->get(route('identity-confirmation.finish'), ['X-Requested-With' => 'XMLHttpRequest'])->assertRedirect($security);

    // Fortify answers with back(), and a browser may omit the Referer.
    $draft = ['current_password' => 'password', 'password' => 'changed-passphrase', 'password_confirmation' => 'changed-passphrase'];
    $context = $this->putJson(route('user-password.update'), $draft)->assertStatus(423)->json('context');
    $this->put(route('user-password.update'), $draft, [PROOF_HEADER => identityProof($this, $context)['proof']])
        ->assertRedirect($security);
});

it('resumes a confirmed personal data export on the profile page, which downloads it natively', function () {
    signInForConfirmation($this, User::factory()->create());
    $export = route('profile.export');

    $this->get($export)->assertRedirect(route('password.confirm'));
    identityProof($this, 'recent');
    $this->get(route('identity-confirmation.finish'))->assertRedirect(route('profile.edit'));
    $this->get(route('profile.edit'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('status', ProfileController::EXPORT_READY));
    $this->get($export)->assertOk()->assertHeader('Content-Disposition');
});

it('lets a factor change finish its one return to Security and challenges any other visit', function () {
    signInForConfirmation($this, User::factory()->create());
    identityProof($this, 'recent');
    $security = route('security.edit');
    $draft = ['current_password' => 'password', 'password' => 'changed-passphrase', 'password_confirmation' => 'changed-passphrase'];
    $reload = ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(), 'X-Inertia-Partial-Component' => 'settings/security', 'X-Inertia-Partial-Data' => 'passkeys'];

    $changed = confirmedRequest($this, 'PUT', route('user-password.update'), $draft, $security)->assertRedirect($security);
    // The browser follows the redirect with the headers of the request it answers.
    $followed = [PROOF_HEADER => $changed->baseRequest->headers->get(PROOF_HEADER)];
    // Another request in between does not use the allowance up. A partial read is not the awaited
    // page, and neither is a visit from another tab, which has no proof to show.
    $this->get(route('profile.edit'))->assertOk();
    $this->get($security, [...$reload, ...$followed])->assertStatus(423);
    $this->get($security)->assertRedirect(route('password.confirm'));
    $this->get($security, $followed)->assertOk();
    $this->get($security, $followed)->assertRedirect(route('password.confirm'));

    $draft = ['current_password' => 'changed-passphrase', 'password' => 'another-passphrase', 'password_confirmation' => 'another-passphrase'];
    $context = $this->putJson(route('user-password.update'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context, credentials: ['password' => 'changed-passphrase'])['proof'];
    $this->from($security)->put(route('user-password.update'), $draft, [PROOF_HEADER => $proof])->assertRedirect($security);
    // Of two overlapping visits that both read the allowance from the session, one claims it.
    Cache::add(RequireRecentIdentityMiddleware::SECURITY_CONTINUATION.':'.session(RequireRecentIdentityMiddleware::SECURITY_CONTINUATION.'.slot'), true, 10);
    $this->get($security, [PROOF_HEADER => $proof])->assertRedirect(route('password.confirm'));

    $draft = ['current_password' => 'another-passphrase', 'password' => 'a-third-passphrase', 'password_confirmation' => 'a-third-passphrase'];
    $context = $this->putJson(route('user-password.update'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context, credentials: ['password' => 'another-passphrase'])['proof'];
    $this->from($security)->put(route('user-password.update'), $draft, [PROOF_HEADER => $proof])->assertRedirect($security);
    $this->travel(11)->seconds();
    $this->get($security, [PROOF_HEADER => $proof])->assertRedirect(route('password.confirm'));
});

it('sets up an authenticator app with one confirmation and asks none when there is no enrollment', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $security = route('security.edit');

    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertExactJson([]);
    $this->getJson(route('two-factor.secret-key'))->assertNotFound();

    $enabled = confirmedRequest($this, 'POST', route('two-factor.enable'), from: $security)->assertRedirect($security);
    $this->get($security, [PROOF_HEADER => $enabled->baseRequest->headers->get(PROOF_HEADER)])->assertOk();
    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg', 'url']);
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    $code = (new Google2FA)->getCurrentOtp($secret);
    $this->from($security)->post(route('two-factor.confirm'), ['code' => $code])->assertRedirect($security)->assertSessionHasNoErrors();
    expect($user->fresh()->two_factor_confirmed_at)->not->toBeNull();
    $this->get($security)->assertOk();

    // The enrollment is over: its secret is a credential again.
    $this->getJson(route('two-factor.qr-code'))->assertStatus(423);
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
});

it('asks again for a pending enrollment this browser did not start or that is older than five minutes', function () {
    $user = User::factory()->create(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP')]);
    signInForConfirmation($this, $user);

    $this->getJson(route('two-factor.qr-code'))->assertStatus(423);
    $this->postJson(route('two-factor.confirm'), ['code' => '000000'])->assertStatus(423);

    confirmedRequest($this, 'POST', route('two-factor.enable'))->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertOk();
    $this->travel(300)->seconds();
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
});

it('refuses a proof held by a browser that was signed out while its request waited', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $draft = ['email' => 'new@example.test'];
    $context = $this->patchJson(route('profile.update'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];

    // The session check has passed when the route middleware is built: the revocation lands after it.
    $this->app->resolving(RequireIdentityConfirmationMiddleware::class, function (): void {
        BrowserSession::query()->update(['revoked_at' => now()]);
    });
    $this->patchJson(route('profile.update'), $draft, [PROOF_HEADER => $proof])->assertStatus(423);
    expect($user->fresh()->email)->toBe($user->email)
        // The refusal is recorded although nothing else of the request is kept.
        ->and(Activity::query()->where('event', 'identity_confirmation')->where('properties->outcome', 'protected.proof_denied')->count())->toBe(1);
});

it('ends the confirmations of a browser that signs itself out inside a confirmed action', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');
    $this->getJson(route('security.edit'))->assertOk();
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => 'recent', 'method' => 'password'])
        ->assertOk()->json('attempt');
    $sessionId = session()->getId();

    confirmedRequest($this, 'DELETE', route('browser-sessions.destroy'), from: route('browser-sessions.index'))->assertRedirect(route('login'));
    $this->assertGuest();

    // Let an authenticated request reach Access with the prior session ID despite the registry revocation.
    session()->setId($sessionId);
    signInForConfirmation($this, $user);
    $this->getJson(route('security.edit'))->assertStatus(423);
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password'])
        ->assertForbidden()->assertJsonPath('code', 'step_up_verify_caller_denied');
});

it('no longer accepts a role assignment proof after the role is replaced or grants something else', function (bool $isReplaced) {
    $this->seed(PermissionSeeder::class);
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $url = route('users.update', $target);
    $draft = [
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => $target->email, 'timezone' => 'UTC',
        'is_active' => true, 'roles' => [RoleEnum::Admin->value],
    ];
    $context = $this->putJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];

    $role = Role::findByName(RoleEnum::Admin->value, 'web');
    if ($isReplaced) {
        $replacement = $role->replicate(['public_id']);
        $role->update(['name' => 'former-admin']);
        $replacement->save();
    } else {
        $role->revokePermissionTo($role->permissions()->firstOrFail());
    }
    $this->putJson($url, $draft, [PROOF_HEADER => $proof])->assertStatus(423);
    expect($target->fresh()->hasRole(RoleEnum::Admin->value))->toBeFalse();
})->with(['permissions changed' => [false], 'replaced under the same name' => [true]]);

it('refuses a confirmed role assignment when the role changes before the write resolves it', function () {
    $this->seed(PermissionSeeder::class);
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $target = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $url = route('users.update', $target);
    $draft = [
        'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => $target->email, 'timezone' => 'UTC',
        'is_active' => true, 'roles' => [RoleEnum::Admin->value],
    ];
    $context = $this->putJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];

    // A role write path that skips the binding's lock: it lands after the proof matched and before the names resolve.
    $this->app->resolving(SyncUserRolesAction::class, function (): void {
        $role = Role::findByName(RoleEnum::Admin->value, 'web');
        $role->revokePermissionTo($role->permissions()->firstOrFail());
    });
    $this->putJson($url, $draft, [PROOF_HEADER => $proof])->assertStatus(423);
    expect($target->fresh()->hasRole(RoleEnum::Admin->value))->toBeFalse();
});

it('reads a role binding with the row locks the role save path takes', function () {
    $this->seed(PermissionSeeder::class);
    $role = Role::findByName(RoleEnum::Admin->value, 'web');
    $locking = [];
    DB::listen(function (QueryExecuted $query) use (&$locking): void {
        if (preg_match('/from [`"]?(roles|role_has_permissions)[`"]? .*for update/i', $query->sql, $match) === 1) {
            $locking[] = $match[1];
        }
    });

    app(StepUpActionService::class)->assignedRoles(Request::create('/', 'PUT', ['roles' => [$role->name]]));
    expect($locking)->toBe(['roles', 'role_has_permissions']);
    $locking = [];
    app(SaveRoleAction::class)->execute($role, $role->name, []);
    expect($locking)->toContain('roles');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite has one writer and no row locks.');
