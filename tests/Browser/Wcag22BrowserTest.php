<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

require_once __DIR__.'/BrowserSeedHelpers.php';

/**
 * WCAG 2.2 AA flow evidence for focus visibility, authentication assistance, reused entry and help.
 * The target-size assertion runs in the existing axe smoke with the shared script.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
});

it('applies the personal theme from Account profile', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::Reader->value));

    $page = visit(route('profile.edit', absolute: false));
    $browserPage = $page->page();
    $browserPage->locator('#personal-theme')->click();
    $browserPage->getByRole('option', ['name' => 'Dark', 'exact' => true])->click();
    $page->assertScript("() => document.documentElement.classList.contains('dark')");
    $browserPage->locator('#personal-theme')->click();
    $browserPage->getByRole('option', ['name' => 'Light', 'exact' => true])->click();
    $page->assertScript("() => !document.documentElement.classList.contains('dark')");
});

it('keeps the profile pickers named and focuses the required timezone control', function (string $mode): void {
    $user = assignTestRole(User::factory()->create(['locale' => 'en', 'timezone' => 'Asia/Tokyo']), RoleEnum::Reader->value);
    $this->actingAs($user);

    $page = visitA11y(route('profile.edit', absolute: false), $mode);
    $browserPage = $page->page();
    $timezone = $browserPage->getByRole('combobox', ['name' => 'Timezone', 'exact' => true]);
    expect($timezone->getAttribute('aria-required'))->toBe('true');

    $page->assertScript(<<<'JS'
        () => {
            const trigger = document.querySelector('#timezone');
            const form = trigger.closest('form');
            const input = form.querySelector('input[name="timezone"]');
            const restoreNoValidate = form.noValidate;
            const savedValue = input.value;
            let didSubmit = false;
            const invalidFields = [];
            const trackInvalid = (event) => invalidFields.push(event.target.name);
            const cancelSubmit = (event) => {
                didSubmit = true;
                event.preventDefault();
                event.stopImmediatePropagation();
            };

            form.addEventListener('submit', cancelSubmit, true);
            form.addEventListener('invalid', trackInvalid, true);
            try {
                form.noValidate = false;
                input.value = '';
                form.requestSubmit();
                return [didSubmit, invalidFields, document.activeElement.id];
            } finally {
                input.value = savedValue;
                form.noValidate = restoreNoValidate;
                form.removeEventListener('submit', cancelSubmit, true);
                form.removeEventListener('invalid', trackInvalid, true);
            }
        }
        JS, [false, ['timezone'], 'timezone']);

    $timezone->click();
    expect($browserPage->getByRole('option')->first()->textContent())->toBe('Asia/Tokyo');
    $browserPage->getByRole('combobox', ['name' => 'Search', 'exact' => true])->fill('Rome');
    $browserPage->getByRole('option', ['name' => 'Europe/Rome', 'exact' => true])->click();
    $browserPage->locator('#locale')->click();
    $browserPage->getByRole('option', ['name' => 'Italiano', 'exact' => true])->click();

    $page->assertScript(<<<'JS'
        () => {
            const fields = new FormData(document.querySelector('#timezone').closest('form'));
            return [fields.get('locale'), fields.get('timezone')];
        }
        JS, ['it', 'Europe/Rome'])->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps the focused Groups controls visible above the desktop Save bar', function (string $mode) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $page = visitA11y(route('appearance.sidebar.edit', absolute: false), $mode)
        ->keys('[data-id=groups] .drag-handle', 'Shift+Tab')
        ->keys('css=body', 'Tab')
        ->assertScript("() => document.activeElement.matches('[data-id=groups] .drag-handle')", true);

    $focusScriptPath = getenv('QIICK_WCAG22_FOCUS_SCRIPT');

    if ($focusScriptPath !== false) {
        expect(is_file($focusScriptPath))->toBeTrue();
        $focusAssertion = rtrim(trim((string) file_get_contents($focusScriptPath)), ';');
        // The Save bar is translucent. This desktop case requires the focused control's centre to stay exposed.
        $result = $page->script("() => ({$focusAssertion})(null)");
        assertSharedWcag22Result($result, 'appearance.sidebar.edit');
        expect($result['needsReview'])->toBe([]);

        return;
    }

    $page->assertScript(<<<'JS'
            () => {
                const active = document.activeElement;
                const bounds = active.getBoundingClientRect();
                const hit = document.elementFromPoint(bounds.left + bounds.width / 2, bounds.top + bounds.height / 2);

                return active.contains(hit);
            }
            JS, true);
})->with(['light', 'dark']);

it('keeps the Groups grip and switch above the Save bar while tabbing in both directions on mobile', function (string $mode) {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    $page = visitA11y(route('appearance.sidebar.edit', absolute: false), $mode)
        ->resize(375, 812)
        ->click('[data-id=dashboard] .drag-handle');

    foreach (['Tab' => ['grip', 'switch'], 'Shift+Tab' => ['switch', 'grip']] as $key => $expectedOrder) {
        $visitedControls = [];

        for ($step = 0; $step < 40 && count($visitedControls) < 2; $step++) {
            $page->keys('css=body', $key);
            $result = $page->script(<<<'JS'
                () => {
                    const control = document.activeElement;
                    const isGrip = control.matches('[data-id=groups] .drag-handle');
                    if (!isGrip && !control.matches('#module-groups')) return null;

                    const bounds = control.getBoundingClientRect();
                    const save = document.querySelector('[data-test=appearance-sidebar-settings-save]');
                    const bar = save.parentElement.parentElement.getBoundingClientRect();
                    const hit = document.elementFromPoint(bounds.left + bounds.width / 2, bounds.top + bounds.height / 2);
                    const style = getComputedStyle(control);
                    const canvas = document.createElement('canvas');
                    const context = canvas.getContext('2d');
                    const luminance = (color) => {
                        context.clearRect(0, 0, 1, 1);
                        context.fillStyle = color;
                        context.fillRect(0, 0, 1, 1);
                        const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;
                        const linear = (channel) => {
                            const value = channel / 255;
                            return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
                        };

                        return 0.2126 * linear(red) + 0.7152 * linear(green) + 0.0722 * linear(blue);
                    };
                    const indicator = luminance(style.outlineColor);
                    const surface = luminance(getComputedStyle(document.body).backgroundColor);

                    return {
                        control: isGrip ? 'grip' : 'switch',
                        hasClearFocus: control.contains(hit) && bounds.bottom + 4 <= bar.top,
                        withVisibleOutline: style.outlineStyle === 'solid' && parseFloat(style.outlineWidth) >= 2,
                        contrast: (Math.max(indicator, surface) + 0.05) / (Math.min(indicator, surface) + 0.05),
                    };
                }
                JS);

            if ($result !== null) {
                $visitedControls[] = $result['control'];
                expect($result['hasClearFocus'])->toBeTrue("{$result['control']} must clear the Save bar when pressing {$key}.");
                expect($result['withVisibleOutline'])->toBeTrue()->and($result['contrast'])->toBeGreaterThanOrEqual(3);
            }
        }

        expect($visitedControls)->toBe($expectedOrder);
        $page->keys('css=body', 'Tab');
    }
})->with(['light', 'dark']);

it('supports password paste and password-manager autocomplete at sign-in', function () {
    visit('/login')
        ->type('email', 'browser-test@example.test')
        ->keys('#email', ['ControlOrMeta+a', 'ControlOrMeta+c'])
        ->keys('#password', 'ControlOrMeta+v')
        ->assertValue('#password', 'browser-test@example.test')
        ->assertAttribute('#password', 'autocomplete', 'current-password');
});

it('supports pasting an authentication code into the two-factor challenge', function () {
    $user = User::factory()->withTwoFactor()->create();

    visit('/login')
        // Copy known digits before signing in so paste exercises the real browser event.
        ->type('email', '123456')
        ->keys('#email', ['ControlOrMeta+a', 'ControlOrMeta+c'])
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Log in')
        ->assertPresent('input[name=code]')
        ->keys('input[name=code]', 'ControlOrMeta+v')
        ->assertValue('input[name=code]', '123456');
});

it('reuses the recovery email on the reset form', function () {
    visit('/reset-password/browser-test-token?email=browser-test%40example.test')
        ->assertValue('input[name=email]', 'browser-test@example.test');
});

it('opens keyboard help consistently across pages in the authenticated shell', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
    seededA11yProject();

    foreach (['dashboard', 'profile.edit'] as $routeName) {
        visit(route($routeName, absolute: false))
            ->keys('#main-content', 'Shift+Slash')
            ->assertSeeIn('[role=dialog] [data-slot=dialog-title]', 'Keyboard shortcuts');
    }
});
