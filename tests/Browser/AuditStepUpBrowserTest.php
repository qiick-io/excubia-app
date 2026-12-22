<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    signInForConfirmation($this, assignTestRole(User::factory()->create(), RoleEnum::Admin->value));
});

it('confirms project deletion in one dialog and keeps the project when cancelled', function () {
    $project = Project::factory()->create(['name' => 'Internal tools']);
    $trigger = '#project-'.$project->public_id.'-actions';
    $dialog = '[role="alertdialog"]';
    $page = visit(route('projects.index', absolute: false));

    $page->click($trigger)->click('[role="menuitem"]:text-is("Delete")')
        ->waitForText('Confirm it’s you')->assertSee('Permanently delete Internal tools');
    $page->page()->locator(':focus')->press('Escape');
    $page->assertVisible($trigger.':focus')->assertSee($project->name);

    $page->click($trigger)->click('[role="menuitem"]:text-is("Delete")')
        ->waitForText('Confirm it’s you')->fill($dialog.' input[autocomplete="off"]', $project->name);
    confirmBrowserIdentity($page)->assertDontSee($project->name)->assertNoJavaScriptErrors();
    expect(Project::query()->whereKey($project->id)->exists())->toBeFalse();
});

it('downloads a filtered activity export after confirming in the dialog', function () {
    $url = route('activity-logs.index', ['search' => 'Reviewed export'], absolute: false);
    $page = visit($url)->press('Export CSV')->waitForText('Confirm it’s you');
    $page->assertSee('Download the filtered activity log');
    $page->page()->locator(':focus')->press('Escape');
    $page->assertVisible('button:focus:text-is("Export CSV")');
    expect(Activity::query()->forEvent(ActivityEventEnum::ActivityExported->value)->exists())->toBeFalse();

    $page->press('Export CSV')->waitForText('Confirm it’s you');
    confirmBrowserIdentity($page)->assertPathIs('/activity-logs')->assertNoJavaScriptErrors();

    $export = fn () => Activity::query()->forEvent(ActivityEventEnum::ActivityExported->value)->first();
    for ($attempt = 0; $attempt < 50 && $export() === null; $attempt++) {
        usleep(100_000);
    }
    expect($export()?->properties->get('filters')['search'])->toBe('Reviewed export');
});
