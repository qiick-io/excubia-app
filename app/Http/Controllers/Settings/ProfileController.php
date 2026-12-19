<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\DeleteUserAction;
use App\Data\AlertFilterData;
use App\Enums\AlertEventEnum;
use App\Enums\SeverityEnum;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use App\Services\ErasureOrchestratorService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /** Session status that makes the profile page start the personal data download. */
    public const string EXPORT_READY = 'personal-data-export-ready';

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request, #[CurrentUser] User $user): Response
    {

        return Inertia::render('settings/profile', [
            // User implements MustVerifyEmail: every account confirms its email.
            'mustVerifyEmail' => true,
            'status' => $request->session()->get('status'),
            'timezones' => timezone_identifiers_list(),
            // Alert emails (#22) and in-app alerts (#296), for users who can see projects.
            'alertSubscription' => $user->can('viewAny', Project::class) ? [
                'has_alert_emails' => (bool) $user->has_alert_emails,
                'has_alert_in_app' => (bool) $user->has_alert_in_app,
                'filter' => AlertFilterData::fromStored($user->alert_email_filters, SeverityEnum::High)->toArray(),
                'events' => AlertEventEnum::selectableValues(),
                'severities' => SeverityEnum::values(),
                'projects' => Project::query()->visibleTo($user)->orderBy('name')->get(['id', 'name'])->map(fn (Project $project): array => ['id' => $project->id, 'name' => $project->name])->all(),
                'projectGroups' => ProjectGroup::query()->whereHas('projects', fn ($groupProjects) => $groupProjects->visibleTo($user))->orderBy('name')->get(['id', 'name'])->map(fn (ProjectGroup $projectGroup): array => ['id' => $projectGroup->id, 'name' => $projectGroup->name])->all(),
            ] : null,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, #[CurrentUser] User $user, ErasureOrchestratorService $erasure): RedirectResponse
    {
        $attributes = $request->validated();
        if ($request->attributes->get(RequireIdentityConfirmationMiddleware::APPROVED_ACTION) !== 'profile.update') {
            unset($attributes['email']);
        }
        $user->fill($attributes);

        $previousEmail = $user->isDirty('email') && $user->hasVerifiedEmail() ? $user->getRawOriginal('email') : null;
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $localeChanged = $user->isDirty('locale');
        $locale = $user->locale;

        // Never after the account's erasure began (a request authorised just before it).
        $user->getConnection()->transaction(function () use ($user, $erasure, $previousEmail): void {
            $erasure->lockLiveUser($user);
            $user->save();
            if (is_string($previousEmail)) {
                Notification::route('mail', $previousEmail)->notify(new AccountConfirmationChangedNotification(emailChanged: true));
            }
        });

        $redirect = to_route('profile.edit');

        if ($localeChanged && $locale !== '') {
            return $redirect->cookie('locale', $locale, 60 * 24 * 365);
        }

        return $redirect;
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request, #[CurrentUser] User $user, DeleteUserAction $deleteUser): RedirectResponse
    {
        // The guard may refuse the deletion: keep the session until it has succeeded.
        $deleteUser->execute($user);

        // The erasure cleared the token in the database; logout() would write a new one onto the
        // tombstone from this request's copy.
        $user->setRememberToken(null);
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
