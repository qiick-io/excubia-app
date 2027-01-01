<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Project;
use App\Models\User;
use App\Services\StepUp\StepUpActionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Support\SessionKey;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\StepUp\StepUpService;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

it('scopes recent confirmation to its page flow and expires it at the five-minute boundary', function () {
    $this->freezeSecond();
    signInForConfirmation($this, User::factory()->create());
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
    identityProof($this, 'recent');
    $this->get(route('security.edit'))->assertOk();
    $context = $this->getJson(route('browser-sessions.index'))->assertStatus(423)->json('context');
    identityProof($this, $context);
    $this->getJson(route('security.edit'))->assertStatus(423);
    $this->travel(299)->seconds();
    $this->get(route('browser-sessions.index'))->assertOk();
    $this->travel(1)->seconds();
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
});

it('shows the session termination offer after a verified password change without extending confirmation', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');
    $security = route('security.edit');
    $draft = ['current_password' => 'password', 'password' => 'changed-passphrase', 'password_confirmation' => 'changed-passphrase'];
    $url = route('user-password.update');

    $context = $this->putJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->from($security)->put($url, $draft, [RequireIdentityConfirmationMiddleware::PROOF => $proof])
        ->assertRedirect($security);
    $this->get($security, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertOk()->assertInertia(fn ($page) => $page->whereType('sessionTerminationOfferKey', 'integer'));
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
    $this->getJson($security)->assertStatus(423);

    $this->from($security)->delete(route('security.dismiss-browser-session-termination-offer'))->assertRedirect($security);
    $this->get($security)->assertOk()->assertInertia(fn ($page) => $page->where('sessionTerminationOfferKey', null));
    $this->getJson($security)->assertStatus(423);
});

it('binds a password-only proof to one email change and preserves profile-only edits', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $url = route('profile.update');
    $draft = [
        'first_name' => 'Updated', 'last_name' => 'Name', 'email' => 'new@example.test',
        'username' => 'updated', 'locale' => 'en', 'timezone' => 'UTC',
    ];
    $this->patch($url, [...$draft, 'email' => $user->email])->assertRedirect();
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $headers = [RequireIdentityConfirmationMiddleware::PROOF => $proof];

    $this->patchJson($url, [...$draft, 'email' => 'different@example.test'], $headers)->assertStatus(423);
    $this->patch($url, $draft, $headers)->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe('new@example.test');
    $this->patchJson($url, [...$draft, 'email' => 'third@example.test'], $headers)->assertStatus(423);
});

it('binds confirmation to the content of any file included in the submitted draft', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $draft = [
        'first_name' => 'Updated', 'last_name' => 'Name', 'email' => 'new@example.test',
        'username' => 'updated', 'locale' => 'en', 'timezone' => 'UTC',
    ];
    $url = route('profile.update');
    $json = ['Accept' => 'application/json'];
    $original = [...$draft, 'attachment' => UploadedFile::fake()->createWithContent('attachment.txt', 'original')];
    $context = $this->patch($url, $original, $json)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $changed = [...$draft, 'attachment' => UploadedFile::fake()->createWithContent('attachment.txt', 'changed')];

    $this->patch($url, $changed, [...$json, RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertStatus(423);
    expect($user->fresh()->email)->toBe($user->email);
    $this->patch($url, $original, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe($draft['email']);
});

it('requires the typed name and removes a password-only account with the matching proof', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);

    $url = route('profile.destroy');
    $context = $this->deleteJson($url)->assertStatus(423)->assertJsonPath('typed_name', $user->name)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password', 'typed_name' => 'Wrong name'])->assertUnprocessable();
    $proof = identityProof($this, $context, credentials: ['password' => 'password', 'typed_name' => $user->name])['proof'];
    $this->delete($url, ['typed_name' => $user->name], [RequireIdentityConfirmationMiddleware::PROOF => $proof])
        ->assertRedirect('/')->assertSessionHas(SessionKey::CLEAR_HISTORY, true);
    expect(User::withTrashed()->findOrFail($user->id)->trashed())->toBeTrue();
});

it('never offers a password alone for a passkey holder changing email, deleting their account or removing a passkey', function () {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    signInForConfirmation($this, $user);

    $emailContext = $this->patchJson(route('profile.update'), ['email' => 'other@example.test'])->assertStatus(423)->json('context');
    $deleteContext = $this->deleteJson(route('profile.destroy'))->assertStatus(423)->json('context');
    $passkeyContext = $this->deleteJson(route('passkey.destroy', $passkey))->assertStatus(423)->json('context');

    foreach ([$emailContext, $deleteContext, $passkeyContext] as $context) {
        $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertOk()->assertExactJson(['methods' => ['passkey']]);
        $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    }
});

it('denies protected writes and confirmation discovery during impersonation', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $this->withSession(['impersonated_by' => User::factory()->create()->id]);

    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertForbidden();
    $this->getJson(route('security.edit'))->assertForbidden();
    $this->patchJson(route('profile.update'), ['email' => 'other@example.test'])->assertForbidden();
});

it('claims a saved code only once and returns a replacement proof rather than a reusable confirmation', function () {
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Lost', 'credential_id' => 'lost-passkey', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $code = $user->recoveryCodes()[0];
    signInForConfirmation($this, $user);
    $context = $this->postJson(route('passkey.store'), ['name' => 'Replacement', 'replace_lost_passkey' => true])
        ->assertStatus(423)->json('context');
    $confirmation = identityProof($this, $context, 'recovery_code', ['code' => $code]);
    $next = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'recovery_code'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $next, 'code' => $code])->assertUnprocessable();
    $this->getJson(route('security.edit'))->assertStatus(423);
    $this->deleteJson(route('profile.destroy'), headers: [RequireIdentityConfirmationMiddleware::PROOF => $confirmation['proof']])->assertStatus(423);
});

it('mounts confirmation on every audited named route', function () {
    $routes = Route::getRoutes();
    $writes = ['projects.update', 'projects.destroy', 'project.update', 'ai-settings.update', 'ai-tools.update', 'project-groups.update', 'project-groups.destroy', 'users.*', 'groups.*', 'roles.*', 'permissions.*', 'api-keys.*', 'browser-sessions.*', 'connected-apps.*', 'project.security.*', 'projects.token.*', 'mcp-oauth.admin.grants.*'];
    $sensitive = [
        'profile.export', 'activity-logs.export',
        'profile.update', 'profile.destroy', 'user-password.update', 'passkey.store', 'passkey.destroy', 'two-factor.*',
        'passport.authorizations.approve', 'projects.store', 'project.integrations.update', 'project.integrations.mcp-oauth.*',
        'project.integrations.webhook-*',
    ];
    $exceptions = ['two-factor.login', 'two-factor.login.store'];
    $expected = collect($routes->getRoutes())->filter(fn ($route) => $route->getName() !== null
        && ! in_array($route->getName(), $exceptions, true)
        && (Str::is($sensitive, $route->getName())
            || (Str::is($writes, $route->getName()) && array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== [])))
        ->map(fn ($route) => $route->getName())->values()->all();

    expect(StepUpActionService::PROTECTED)->toEqualCanonicalizing($expected);
    foreach ($expected as $name) {
        expect($routes->getByName($name)?->middleware())->toContain(RequireIdentityConfirmationMiddleware::class);
    }
});

it('confirms the exact project name before deleting it', function () {
    $this->seed(PermissionSeeder::class);
    $actor = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    signInForConfirmation($this, $actor);
    $project = Project::factory()->create(['name' => 'Internal tools']);
    $url = route('projects.destroy', $project);

    $context = $this->deleteJson($url)->assertStatus(423)
        ->assertJsonPath('typed_name', $project->name)->json('context');
    expect(Project::query()->whereKey($project->id)->exists())->toBeTrue();
    $proof = identityProof($this, $context, credentials: ['password' => 'password', 'typed_name' => $project->name])['proof'];
    $this->delete($url, headers: [
        RequireIdentityConfirmationMiddleware::PROOF => $proof,
        'X-Identity-Confirmation-Name' => rawurlencode($project->name),
    ])->assertRedirect();
    expect(Project::query()->whereKey($project->id)->exists())->toBeFalse();
});

it('requires action-specific proof for instance settings and binds each export to its reviewed request', function () {
    $this->seed(PermissionSeeder::class);
    $this->freezeSecond();
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $activity = route('activity-logs.export', ['format' => 'csv', 'event' => 'login']);
    identityProof($this, 'recent');
    $context = $this->getJson($activity)->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => identityProof($this, $context)['proof']];
    $this->getJson(route('profile.export'), $proof)->assertStatus(423);
    $this->getJson(route('activity-logs.export', ['format' => 'csv', 'event' => 'logout']), $proof)->assertStatus(423);

    $settings = [
        'activity_keep_latest' => 1000, 'activity_retention_days' => 365, 'stale_after_hours' => 24, 'pennant_stale_after_days' => 30,
        'reports_kept_per_project' => 30, 'runtime_retention_days' => 14, 'exceptions_retention_days' => 90,
    ];
    foreach (['project.update' => $settings, 'ai-settings.update' => ['isEnabled' => true], 'ai-tools.update' => ['tools' => []]] as $name => $draft) {
        $this->putJson(route($name), $draft)->assertStatus(423)->assertJsonPath('purpose', $name);
    }

    $this->travel(299)->seconds();
    $this->getJson($activity, $proof)->assertOk();
    $this->getJson($activity, $proof)->assertStatus(423);
    $newContext = $this->getJson($activity)->assertStatus(423)->json('context');
    $newProof = [RequireIdentityConfirmationMiddleware::PROOF => identityProof($this, $newContext)['proof']];
    $this->travel(300)->seconds();
    $this->getJson($activity, $newProof)->assertStatus(423);
});

it('requires a strong method when a passkey-holding admin edits their own account or another account’s credentials', function (bool $editsSelf, string $field) {
    $this->seed(PermissionSeeder::class);
    $actor = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $target = $editsSelf ? $actor : assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $actor->passkeys()->create(['name' => 'Admin key', 'credential_id' => 'admin-key', 'credential' => []]);
    signInForConfirmation($this, $actor);

    $url = route('users.update', $target);
    $draft = [
        'first_name' => $target->first_name, 'last_name' => $target->last_name, 'email' => $target->email, 'timezone' => 'UTC',
        'roles' => $target->getRoleNames()->all(), 'is_active' => true,
    ];
    $context = $this->putJson($url, [...$draft, $field => $field === 'email' ? 'changed@example.test' : 'different-long-password'])
        ->assertStatus(423)->json('context');
    $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertOk()->assertExactJson(['methods' => ['passkey']]);
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    expect($target->fresh()->email)->toBe($target->email)->and($target->fresh()->password)->toBe($target->password);
})->with([[true, 'email'], [true, 'password'], [false, 'email'], [false, 'password']]);

it('uses the cookie session behind HTTP Basic while refusing bearer and API credentials', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $headers = ['Authorization' => 'Basic '.base64_encode('proxy:fixture')];
    $url = route('profile.update');
    $draft = [
        'first_name' => 'Updated', 'last_name' => 'Name', 'email' => 'basic@example.test',
        'username' => 'updated', 'locale' => 'en', 'timezone' => 'UTC',
    ];

    $this->patchJson($url, $draft, ['Authorization' => 'Bearer fixture'])->assertForbidden();
    $this->patchJson($url, $draft, [...$headers, 'X-Api-Key' => 'fixture'])->assertForbidden();
    $context = $this->patchJson($url, $draft, $headers)->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'], $headers)
        ->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password'], $headers)
        ->assertOk()->json('proof');
    $this->patch($url, $draft, [...$headers, RequireIdentityConfirmationMiddleware::PROOF => $proof])
        ->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe($draft['email']);
});

it('claims an authenticator code across login and step-up for its entire accepted window', function () {
    $this->freezeSecond();
    $secret = 'JBSWY3DPEHPK3PXP';
    $user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ]);
    signInForConfirmation($this, $user);
    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));

    identityProof($this, 'recent', 'totp', ['code' => $code]);
    $stepUp = app(StepUpService::class);
    expect($stepUp->verifySignInTotp(request(), $user, $code))->toBeFalse();
});

it('refuses a password proof after a new passkey changes the account assurance floor', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $url = route('profile.update');
    $draft = ['email' => 'new@example.test'];
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];

    $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'new-passkey', 'credential' => []]);
    $this->patchJson($url, $draft, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertStatus(423);
    expect($user->fresh()->email)->toBe($user->email);
});
