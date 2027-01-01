<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';
require_once __DIR__.'/BrowserIdentityConfirmation.php';

/**
 * The admin lists on the registry DataTable (app-ui #28): header sorting is done by the server
 * through the URL, and activity log rows expand in place.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('sorts the users list from the column header', function () {
    $this->actingAs(assignTestRole(User::factory()->create(['first_name' => 'Zed', 'last_name' => 'Admin']), RoleEnum::SuperAdmin->value));
    User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    visit(route('users.index', absolute: false))
        ->click('thead button:has-text("Name")')
        ->click('Sort ascending')
        ->assertQueryStringHas('sort', 'name')
        ->assertQueryStringHas('direction', 'asc')
        ->assertSeeIn('tbody tr:first-child', 'Ada Lovelace')
        ->assertNoJavaScriptErrors();
});

it('sorts users, groups and project groups by creation date from the Created header', function (string $route) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    // An empty groups/project-groups list renders the onboarding empty state instead of the
    // table (the bar never disappears, but the sortable header only exists once a record does),
    // so seed one row to exercise the Created header sort.
    match ($route) {
        'groups.index' => UserGroup::create(['name' => 'Admins']),
        'project-groups.index' => ProjectGroup::create(['name' => 'Acme']),
        default => null,
    };

    // Tables sort from their headers (app-ui#325): the date sort lives in the Created column.
    visit(route($route, absolute: false))
        ->click('thead button:has-text("Created")')
        ->click('Sort ascending')
        ->assertQueryStringHas('sort', 'created_at')
        ->assertQueryStringHas('direction', 'asc')
        ->assertAttribute('thead th[aria-sort="ascending"]', 'aria-sort', 'ascending')
        ->assertNoJavaScriptErrors();
})->with(['users.index', 'groups.index', 'project-groups.index']);

it('keeps the filter bar on the groups list when it is empty (first use)', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    visit(route('groups.index', absolute: false))
        ->assertSee('No groups yet.')
        ->assertSee('New group')
        // The bar never disappears: it stays, with every control aria-disabled above the
        // onboarding empty state.
        ->assertVisible('[data-slot="filter-bar"]')
        ->assertAttribute('input[placeholder="Search groups…"]', 'aria-disabled', 'true')
        ->assertNoJavaScriptErrors();
});

it('shows FilterBarNoResults when the groups search matches nothing, keeping the bar', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    UserGroup::create(['name' => 'Admins']);

    visit(route('groups.index', absolute: false))
        ->fill('input[placeholder="Search groups…"]', 'zzz-no-match')
        ->assertSee('No results for these filters')
        ->assertVisible('[data-slot="filter-bar"]')
        ->assertVisible('input[placeholder="Search groups…"]')
        ->assertNoJavaScriptErrors();
});

it('opens group edit links by UUID and shows the list for numeric bookmarks', function (string $mode): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Admin->value));
    $group = UserGroup::query()->create(['name' => 'Support team']);
    $index = route('groups.index', ['search' => $group->name], absolute: false);
    $page = visit($index);
    $page = $mode === 'dark' ? $page->inDarkMode() : $page->inLightMode();

    $page->click('Support team')
        ->assertValue('#group_name', $group->name)
        ->assertQueryStringHas('edit', $group->public_id)
        ->assertQueryStringHas('search', $group->name);

    $page->navigate(route('groups.index', ['search' => $group->name, 'edit' => $group->public_id], absolute: false))
        ->assertValue('#group_name', $group->name)
        ->assertNoJavaScriptErrors();

    $page->navigate(route('groups.index', ['search' => $group->name, 'edit' => $group->id], absolute: false))
        ->waitForText($group->name)
        ->assertMissing('#group_name')
        ->click('Support team')
        ->assertQueryStringHas('edit', $group->public_id)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('assigns a group from the user drawer after identity confirmation', function (string $mode): void {
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::Admin->value));
    $target = assignTestRole(User::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']), RoleEnum::Reader->value);
    $group = UserGroup::query()->create(['name' => 'Support team']);
    $page = visit(route('users.index', ['search' => $target->email], absolute: false));
    $page = $mode === 'dark' ? $page->inDarkMode() : $page->inLightMode();

    $page->click('Grace Hopper')
        ->click('Support team')
        ->click('[data-test="user-form-footer"] button[type="submit"]');

    confirmBrowserIdentity($page)->waitForText('User updated.')
        ->assertMissing('#user_group_ids')
        ->waitForText($group->name)
        ->assertNoJavaScriptErrors();
    expect($target->groups()->pluck('user_groups.public_id')->all())->toBe([$group->public_id]);
})->with(['light', 'dark']);

it('keeps the filter bar on the project groups list when it is empty (first use)', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    visit(route('project-groups.index', absolute: false))
        ->assertSee('No project groups yet.')
        ->assertSee('New project group')
        ->assertVisible('[data-slot="filter-bar"]')
        ->assertAttribute('input[placeholder="Search project groups…"]', 'aria-disabled', 'true')
        ->assertNoJavaScriptErrors();
});

it('shows FilterBarNoResults when the project groups search matches nothing, keeping the bar', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    ProjectGroup::create(['name' => 'Acme']);

    visit(route('project-groups.index', absolute: false))
        ->fill('input[placeholder="Search project groups…"]', 'zzz-no-match')
        ->assertSee('No results for these filters')
        ->assertVisible('[data-slot="filter-bar"]')
        ->assertVisible('input[placeholder="Search project groups…"]')
        ->assertNoJavaScriptErrors();
});

it('opens the projects in a group from the row and keeps group editing in its menu', function (string $mode): void {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $group = ProjectGroup::create(['name' => 'Client services']);
    $group->projects()->attach(Project::factory()->create(['name' => 'Billing API']));
    Project::factory()->create(['name' => 'Unrelated project']);
    $index = route('project-groups.index', absolute: false);
    $children = route('project-groups.projects.index', $group->public_id, false);

    $pending = visit($index);
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->keys('tbody a[href="'.$children.'"]', 'Enter')
        ->assertPathIs($children)
        ->assertSee('Billing API')
        ->assertDontSeeIn('tbody', 'Unrelated project')
        ->assertSeeIn('nav[aria-label="Breadcrumb"] a[href="'.$children.'"]', 'Client services')
        ->assertSeeIn('nav[aria-label="Breadcrumb"] [aria-current="page"]', 'Projects')
        ->click('nav[aria-label="Breadcrumb"] a[href="'.$index.'"]')
        ->keys('tbody button[aria-label="More actions"]', 'Enter')
        ->keys('[role="menuitem"]:has-text("Edit")', 'Enter')
        ->assertPresent('[role="dialog"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows the findings filter bar before the first report (#615)', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = Project::factory()->create(['name' => 'Shop', 'slug' => 'shop']);

    // No report has arrived yet: the Findings tab still shows its filter bar with the empty
    // state in place of the table.
    visit(route('projects.view', [$project, 'findings'], false))
        ->assertVisible('[data-slot="filter-bar"]')
        ->assertVisible('input[placeholder="Search findings…"]')
        ->assertSee('No issues')
        ->assertNoJavaScriptErrors();
});

it('keeps super-admin exclusive in the user form role picker', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    visitA11y(route('users.index', absolute: false), $scheme)
        ->click('New user')
        ->assertSee('Permissions from every selected role add up.')
        ->click('[id$="-role-admin"]')
        ->assertAttribute('[id$="-role-admin"]', 'aria-checked', 'true')
        ->click('[id$="-role-super-admin"]')
        ->assertAttribute('[id$="-role-admin"]', 'aria-checked', 'false')
        ->assertDisabled('[id$="-role-admin"]')
        ->assertDisabled('[id$="-role-reader"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('treats the new user password meter as advice without composition warnings', function (string $scheme) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    visitA11y(route('users.index', absolute: false), $scheme)
        ->click('New user')
        ->fill('#user_password', 'chestnutmoonflowers')
        ->assertValue('#user_password', 'chestnutmoonflowers')
        ->assertSee('Password strength')
        ->assertSee('Use at least 15 characters, up to 128.')
        ->assertDontSee('Keep going to meet project password policy.')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows form errors before the identity confirmation and returns to the submit button when it is cancelled', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    signInForConfirmation($this, $admin);
    $submit = 'button:text-is("Create user")';

    $page = visit(route('users.index', absolute: false))
        ->click('New user')
        ->fill('#user_first_name', 'Ada')
        ->fill('#user_email', $admin->email)
        ->fill('#user_password', 'chestnut-moon-flowers')
        ->click('[id$="-role-reader"]')
        ->click($submit)
        ->waitForText('The email has already been taken.')
        ->assertDontSee('Confirm it’s you')
        ->fill('#user_email', 'ada@example.test')
        ->click($submit)
        ->waitForText('Confirm it’s you');
    $page->page()->locator(':focus')->press('Escape');

    $page->assertVisible($submit.':focus')
        ->assertValue('#user_email', 'ada@example.test')
        ->click($submit)->waitForText('Confirm it’s you');
    confirmBrowserIdentity($page)->waitForText('ada@example.test')->assertNoJavaScriptErrors();
    expect(User::query()->where('email', 'ada@example.test')->exists())->toBeTrue();
});

it('expands an activity log row with its details', function () {
    $admin = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    activity()->causedBy($admin)->log('Browser check');
    $this->actingAs($admin);

    visit(route('activity-logs.index', absolute: false))
        ->assertSee('Browser check')
        ->assertDontSee('No field changes recorded.')
        ->click('tbody tr:first-child button')
        ->assertSee('No field changes recorded.')
        ->assertNoJavaScriptErrors();
});

it('selects findings with the registry select column and the toolbar counts them', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $project = seededA11yProject();

    visit(route('projects.view', [$project, 'findings'], false))
        ->click('tbody tr:first-child [role="checkbox"]')
        ->assertSee('1 selected')
        ->click('thead [role="checkbox"]')
        ->assertDontSee('1 selected')
        ->assertNoJavaScriptErrors();
});

it('creates a project group with the project picker and narrows the dashboard to it', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    Project::factory()->create(['name' => 'Acme Shop']);
    Project::factory()->create(['name' => 'Blog']);

    visit(route('project-groups.index', absolute: false))
        ->click('New project group')
        ->fill('#project_group_name', 'Acme')
        ->click('[role="combobox"][aria-label="Projects"]')
        ->click('[role="option"]:has-text("Acme Shop")')
        ->click('#project_group_description')
        ->click('button[type="submit"]')
        ->waitForText('Project group created.')
        // The drawer closes with an animation; the list behind it is inert until then.
        ->wait(1)
        ->assertSeeIn('tbody tr:first-child', 'Acme Shop')
        ->assertNoJavaScriptErrors();

    $acme = ProjectGroup::query()->where('name', 'Acme')->sole();

    visit(route('dashboard', ['group' => $acme->public_id], false))
        ->assertSee('All projects (1)')
        ->assertNoJavaScriptErrors();
});

it('returns focus to the button that opened a drawer when it closes', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $page = visit(route('projects.index', absolute: false))
        ->click('New project')
        ->assertVisible('[role="dialog"]');

    // #422: a drawer opened from a plain button used to leave focus on <body>.
    $page->keys('[role="dialog"]', 'Escape')->wait(1);

    expect($page->script('() => document.activeElement?.textContent?.trim()'))->toBe('New project');
});

it('opens a user from the keyboard: the row takes focus and Enter opens it', function () {
    $this->actingAs(assignTestRole(User::factory()->create(['first_name' => 'Zed', 'last_name' => 'Admin']), RoleEnum::SuperAdmin->value));
    User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    // #424: rows opened only with a mouse click; the registry DataTable (app-ui #268) makes them focusable.
    $page = visit(route('users.index', ['sort' => 'name', 'direction' => 'asc'], false));
    $page->script("() => [...document.querySelectorAll('thead button, thead [role=\"checkbox\"]')].at(-1).focus()");
    $page->keys('thead :focus', 'Tab');

    expect($page->script("() => document.activeElement?.innerText.includes('Ada Lovelace') ?? false"))->toBeTrue();

    $page->keys('tbody tr:focus', 'Enter')
        ->assertVisible('[role="dialog"]')
        ->assertValue('#user_first_name', 'Ada')
        ->assertNoJavaScriptErrors();
});

it('starts the mail settings trail at a linked Settings crumb', function (string $mode): void {
    $this->actingAs(assignTestRole(User::factory()->create(['locale' => 'en']), RoleEnum::SuperAdmin->value));

    $pending = visit(route('mail-settings.edit', absolute: false));
    $page = $mode === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertSeeIn('nav[aria-label="Breadcrumb"] li:first-child a[href="'.route('profile.edit', absolute: false).'"]', 'Settings')
        ->assertSeeIn('nav[aria-label="Breadcrumb"] [aria-current="page"]', 'Mail')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
