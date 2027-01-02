<?php

declare(strict_types=1);

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FleetController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\JobMonitorController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ProjectAlertListController;
use App\Http\Controllers\ProjectAlertsController;
use App\Http\Controllers\ProjectAssigneeController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectExceptionBulkController;
use App\Http\Controllers\ProjectFindingBulkController;
use App\Http\Controllers\ProjectGroupController;
use App\Http\Controllers\ProjectLogoController;
use App\Http\Controllers\ProjectPinController;
use App\Http\Controllers\ProjectReportController;
use App\Http\Controllers\ProjectTokenController;
use App\Http\Controllers\RevokeUserBrowserSessionsController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\RoleFormController;
use App\Http\Controllers\SystemHealthController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserGroupController;
use App\Http\Controllers\UserGroupTrashController;
use App\Http\Controllers\UserPasswordResetController;
use App\Http\Middleware\BindUserGroupWriteTeamMiddleware;
use App\Http\Responses\SsoLogoutResponse;
use App\Models\Activity;
use App\Models\Project;
use App\Services\ProjectAlertsService;
use App\Services\SettingsRepositoryService;
use App\Services\SystemHealthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// No public welcome page: guests land on the login page through the `auth` middleware.
Route::redirect('/', '/dashboard')->name('home');

// Uploaded logo and favicon (Settings → Appearance), public for the login page.
Route::get('branding/{asset}', [BrandingController::class, 'show'])
    ->whereIn('asset', array_keys(SettingsRepositoryService::BRANDING_ASSETS))
    ->name('branding.show');

// First-run wizard (#116): the admin step only while no user exists; then setup-closed.
Route::get('setup', [SetupController::class, 'show'])->name('setup.show');
Route::middleware('throttle:6,1')->group(function (): void {
    Route::post('setup/validate', [SetupController::class, 'validateLink'])->name('setup.validate');
    Route::post('setup/admin', [SetupController::class, 'storeAdmin'])->name('setup.admin.store');
});

// SSO (auth/oidc/redirect, callback and backchannel-logout) is registered by qiick/laravel-oidc
// (#356), throttled in config/oidc.php.
Route::get('auth/oidc/continue-logout', function (Request $request) {
    if ($request->user() !== null || ! is_string(Inertia::getFlashed($request)[SsoLogoutResponse::END_SESSION_URL_FLASH] ?? null)) {
        return to_route('login');
    }

    $response = Inertia::render('auth/sso-logout')->toResponse($request);
    $response->headers->add(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);

    return $response;
})->name('oidc.continue-logout');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // The command palette's server search (#274): JSON, scoped by access in the service.
    Route::get('search', GlobalSearchController::class)->middleware('throttle:60,1')->name('search');

    // The notification centre (#296): the sidebar bell and drawer read and mark the user's own rows.
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');
    Route::post('notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('notifications/unread', [NotificationController::class, 'markUnread'])->name('notifications.unread');

    // Projects are created and edited in a drawer on the list page.
    Route::resource('projects', ProjectController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::resource('project-groups', ProjectGroupController::class)->only(['index', 'store', 'update', 'destroy'])->whereNumber('project_group');
    Route::get('project-groups/{projectGroup:public_id}/projects', [ProjectController::class, 'index'])->whereUuid('projectGroup')->name('project-groups.projects.index');
    // Sidebar pins (#273).
    Route::post('projects/{project:slug}/pin', [ProjectPinController::class, 'store'])->name('projects.pin.store');
    Route::delete('projects/{project:slug}/pin', [ProjectPinController::class, 'destroy'])->name('projects.pin.destroy');
    // The uploaded project logo (#287), for the people who may see the project.
    Route::get('projects/{project:slug}/logo', [ProjectLogoController::class, 'show'])->name('projects.logo');
    Route::get('projects/{project:slug}', [ProjectReportController::class, 'show'])
        ->name('projects.show')
        ->missing(static function (Request $request): RedirectResponse {
            // Keep existing project URLs, including a project whose slug is "create".
            abort_unless($request->route('project') === 'create', 404);
            Gate::authorize('create', Project::class);

            return to_route('projects.index', ['create' => 1]);
        });
    // The project's tabs as their own URLs, so links, back and bookmarks work.
    Route::get('projects/{project:slug}/{view}', [ProjectReportController::class, 'show'])
        ->whereIn('view', ProjectReportController::VIEWS)
        ->name('projects.view');
    Route::post('projects/{project}/token', [ProjectTokenController::class, 'store'])->whereUuid('project')->name('projects.token.rotate');
    Route::delete('projects/{project}/token', [ProjectTokenController::class, 'destroy'])->whereUuid('project')->name('projects.token.revoke');
    Route::post('projects/{project}/system-report', [ProjectReportController::class, 'refresh'])->whereUuid('project')->name('projects.system-report');
    // Bulk actions on the selected exception groups (#276).
    Route::patch('projects/{project}/exceptions/bulk/status', [ProjectExceptionBulkController::class, 'status'])->whereUuid('project')->name('projects.exceptions.bulk.status');
    Route::put('projects/{project}/exceptions/bulk/assignee', [ProjectExceptionBulkController::class, 'assignee'])->whereUuid('project')->name('projects.exceptions.bulk.assignee');
    Route::patch('projects/{project}/exceptions/{exceptionGroup}', [ProjectReportController::class, 'updateException'])->whereUuid('project')->whereUuid('exceptionGroup')->name('projects.exceptions.update');
    Route::put('projects/{project}/findings/bulk/assignee', ProjectFindingBulkController::class)->whereUuid('project')->name('projects.findings.bulk.assignee');
    Route::patch('projects/{project}/findings/{finding}', [ProjectReportController::class, 'updateFinding'])->whereUuid('project')->whereUuid('finding')->name('projects.findings.update');
    // Who is on an exception group or a finding (#254).
    Route::put('projects/{project}/exceptions/{exceptionGroup}/assignee', [ProjectAssigneeController::class, 'exception'])->whereUuid('project')->whereUuid('exceptionGroup')->name('projects.exceptions.assignee');
    Route::put('projects/{project}/findings/{finding}/assignee', [ProjectAssigneeController::class, 'finding'])->whereUuid('project')->whereUuid('finding')->name('projects.findings.assignee');
    // Alert controls on the project's Alerts tab (#114).
    Route::get('projects/{project}/alert-lists/{list}', ProjectAlertListController::class)->whereUuid('project')->whereIn('list', ProjectAlertsService::LISTS)->name('projects.alert-lists.show');
    Route::post('projects/{project}/alert-mutes', [ProjectAlertsController::class, 'storeMute'])->whereUuid('project')->name('projects.alert-mutes.store');
    Route::delete('projects/{project}/alert-mutes/{alertMute}', [ProjectAlertsController::class, 'destroyMute'])->whereUuid('project')->whereNumber('alertMute')->name('projects.alert-mutes.destroy');
    Route::post('projects/{project}/maintenance-windows', [ProjectAlertsController::class, 'storeWindow'])->whereUuid('project')->name('projects.maintenance-windows.store');
    Route::delete('projects/{project}/maintenance-windows/{maintenanceWindow}', [ProjectAlertsController::class, 'destroyWindow'])->whereUuid('project')->whereNumber('maintenanceWindow')->name('projects.maintenance-windows.destroy');
    // Monthly AI budget on the project's AI tab (#129).
    Route::put('projects/{project}/ai-budget', [ProjectAlertsController::class, 'updateAiBudget'])->whereUuid('project')->name('projects.ai-budget.update');

    // Fleet views across the visible projects (#19, #20, #23).
    Route::get('fleet', [FleetController::class, 'show'])->name('fleet.show');
    Route::get('fleet/{view}', [FleetController::class, 'show'])
        ->whereIn('view', FleetController::VIEWS)
        ->name('fleet.view');

    // AI assistant (#17) at /ai, as in externa-core: 404 while `excubia.ai_enabled` is off.
    Route::get('ai', [AssistantController::class, 'index'])->name('ai.index');
    Route::post('ai', [AssistantController::class, 'store'])->middleware('throttle:20,1')->name('ai.store');
    Route::delete('ai/conversations', [AssistantController::class, 'destroy'])->name('ai.conversations.destroy');
    // Approve or reject the write calls a turn waits on (#320).
    Route::post('ai/{conversation}/approvals', [AssistantController::class, 'approve'])->whereUuid('conversation')->middleware('throttle:20,1')->name('ai.approvals');
    Route::get('ai/{conversation}', [AssistantController::class, 'show'])->whereUuid('conversation')->name('ai.show');
    // Forward old links as-is. The destination validates the ID before any lookup.
    Route::redirect('assistant', '/ai');
    Route::get('assistant/{legacyConversationReference}', fn (string $legacyConversationReference) => redirect()->route('ai.show', $legacyConversationReference));

    Route::get('activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
    Route::get('activity-logs/export', [ActivityLogController::class, 'export'])
        ->can('viewAny', Activity::class)
        ->middleware('throttle:activity-export')
        ->name('activity-logs.export');

    // Users and groups are created and edited in drawers on their list pages.
    // The roles the current user may grant, for the role picker of the user and group drawers.
    Route::get('users/assignable-roles', [UserController::class, 'assignableRoles'])->name('users.assignable-roles');
    Route::resource('users', UserController::class)->only(['index', 'store', 'update', 'destroy'])->whereUuid('user');
    Route::resource('groups', UserGroupController::class)->only(['index', 'store', 'update', 'destroy'])
        ->whereUuid('group')
        ->middlewareFor(['store', 'update', 'destroy'], BindUserGroupWriteTeamMiddleware::class);
    Route::post('groups/{group}/restore', [UserGroupTrashController::class, 'restore'])
        ->whereUuid('group')
        ->middleware(BindUserGroupWriteTeamMiddleware::class)
        ->name('groups.restore');
    Route::delete('groups/{group}/force', [UserGroupTrashController::class, 'forceDestroy'])
        ->whereUuid('group')
        ->middleware(BindUserGroupWriteTeamMiddleware::class)
        ->name('groups.force-destroy');
    Route::post('users/{user}/password-reset', UserPasswordResetController::class)
        ->whereUuid('user')
        ->middleware('throttle:6,1')
        ->name('users.password-reset');
    Route::post('users/{user}/revoke-browser-sessions', RevokeUserBrowserSessionsController::class)
        ->whereUuid('user')
        ->middleware('throttle:6,1,browser-session-administration')->name('users.revoke-browser-sessions');
    Route::post('users/revoke-all-browser-sessions', RevokeUserBrowserSessionsController::class)
        ->middleware('throttle:6,1,browser-session-administration')->name('users.revoke-all-browser-sessions');

    // Access settings, as in externa-core: roles, permissions and jobs live under /settings.
    Route::prefix('settings')->whereNumber('role')->group(function () {
        Route::resource('roles', RoleController::class)->except(['show', 'create', 'edit']);
        Route::get('roles/create', [RoleFormController::class, 'create'])->name('roles.create');
        Route::get('roles/{role}/edit', [RoleFormController::class, 'edit'])->name('roles.edit');

        Route::get('permissions', [PermissionController::class, 'index'])->name('permissions.index');
        Route::post('permissions/sync', [PermissionController::class, 'sync'])->name('permissions.sync');

        Route::get('jobs', [JobMonitorController::class, 'index'])->name('jobs.index');
        Route::post('jobs/{uuid}/retry', [JobMonitorController::class, 'retry'])->whereUuid('uuid')->name('jobs.retry');
        Route::delete('jobs/{uuid}', [JobMonitorController::class, 'destroy'])->whereUuid('uuid')->name('jobs.destroy');

        // Health of this install (#117).
        Route::get('system', [SystemHealthController::class, 'index'])->name('system.index');
        Route::get('system/lists/{list}', [SystemHealthController::class, 'listPage'])->whereIn('list', SystemHealthService::LISTS)->name('system.lists.show');
    });
});

require __DIR__.'/settings.php';
