<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('downloads the personal data export after the confirmation page, as a native navigation', function (): void {
    signInForConfirmation($this, User::factory()->create());
    $profile = route('profile.edit', absolute: false);

    $page = visit($profile)->click('[data-test="export-personal-data-button"]');
    confirmBrowserIdentity($page, isDialog: false)->assertPathIs($profile);

    // The file is saved by the browser and the page stays: the export itself is the audited event.
    $exported = fn (): bool => Activity::query()->where('event', ActivityEventEnum::PersonalDataExported->value)->exists();
    for ($attempt = 0; $attempt < 50 && ! $exported(); $attempt++) {
        usleep(100_000);
    }
    expect($exported())->toBeTrue();
    $page->assertPathIs($profile)->assertNoJavaScriptErrors();
});
