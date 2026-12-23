<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\AwaitableWebpage;
use Qiick\BrowserParity\BrowserParityService;
use Tests\BrowserParity\RenderedUiParitySeeder;
use Tests\TestCase;

require_once __DIR__.'/../Browser/BrowserIdentityConfirmation.php';

uses(TestCase::class, RefreshDatabase::class);

$parityRoot = getenv('QIICK_UI_PARITY_ROOT');

if ($parityRoot === false || ! is_file($parityRoot.'/BrowserParityService.php')) {
    throw new RuntimeException('Set QIICK_UI_PARITY_ROOT to the app-ui standards/browser-parity directory.');
}

require_once $parityRoot.'/BrowserParityService.php';

it('preserves the shared rendered UI contract', function (string $scenario, string $scheme): void {
    $this->travelTo(now()->parse(BrowserParityService::FIXTURE_INSTANT));
    config(['app.name' => 'Parity Studio', 'app.locale' => 'en', 'excubia.mcp_enabled' => true]);
    $parity = new BrowserParityService(base_path('qiick-standards.json'));
    $visitScreen = static function (string $route) use ($scheme): AwaitableWebpage {
        $pending = visit(route($route, absolute: false));

        return ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
            ->resize(1280, 720);
    };

    if (str_starts_with($scenario, 'setup/')) {
        if ($scenario === 'setup/closed') {
            User::factory()->create(['email' => RenderedUiParitySeeder::ADMIN_EMAIL]);
        }

        $page = $visitScreen('setup.show');

        if ($scenario === 'setup/closed') {
            $page->waitForText('Already set up');
        } else {
            $page->waitForText('php artisan excubia:setup-link');
            $token = $scenario === 'setup/open' ? app(SetupTokenService::class)->issue() : 'invalid';
            $page->script('window.location.hash = '.json_encode('token='.$token, JSON_THROW_ON_ERROR));

            if ($scenario === 'setup/open') {
                $page->page()->locator('#organisation_name')->waitFor();
            } else {
                $page->waitForText('This setup link is invalid or has expired.');
            }
        }

        $parity->assertRendered($page->page(), $scenario);

        return;
    }

    $this->seed(RenderedUiParitySeeder::class);
    $admin = User::query()->where('email', RenderedUiParitySeeder::ADMIN_EMAIL)->sole();
    signInForConfirmation($this, $admin);

    if (str_starts_with($scenario, 'api-keys/')) {
        if (in_array($scenario, ['api-keys/list', 'api-keys/detail'], true)) {
            RenderedUiParitySeeder::seedApiKey($admin);
        }

        $page = $visitScreen('api-keys.index');
        BrowserParityService::freezeBrowserClock($page->page());
        $root = 'main';

        switch ($scenario) {
            case 'api-keys/list':
                $page->waitForText(RenderedUiParitySeeder::KEY_NAME);
                break;
            case 'api-keys/empty':
                $page->page()->locator('[data-slot="empty"]')->waitFor();
                break;
            case 'api-keys/detail':
                $root = '[data-test="api-key-detail-drawer"]';
                $page->page()->getByText(RenderedUiParitySeeder::KEY_NAME, true)->click();
                $page->page()->locator($root)->waitFor();
                break;
            case 'api-keys/create':
            case 'api-keys/secret':
            case 'api-keys/validation':
                $root = '[data-test="api-key-create-dialog"]';
                $page->page()->locator('header [data-test="api-key-create-open"]')->click();
                $page->page()->locator($root)->waitFor();

                if ($scenario !== 'api-keys/create') {
                    $page->fill('#api-key-create-form-name', RenderedUiParitySeeder::KEY_NAME)
                        ->click('button[id$="-projects"][data-slot="select-trigger"]');
                    $page->page()->getByRole('option', ['name' => 'Read', 'exact' => true])->click();

                    if ($scenario === 'api-keys/validation') {
                        $page->page()->getByRole('textbox', ['name' => 'Expires', 'exact' => true])->fill('not a date');
                    }

                    $page->click('[data-test="api-key-create-submit"]');

                    if ($scenario === 'api-keys/secret') {
                        confirmBrowserIdentity($page);
                        $root = '[data-test="api-key-secret-dialog"]';
                        $page->page()->locator($root.' [data-test="api-key-secret-value"]')->waitFor();
                    } else {
                        $page->page()->locator('input[aria-invalid="true"]')->waitFor();
                    }
                }

                if ($scenario !== 'api-keys/secret') {
                    // The initial live region is mounted before its preview request settles.
                    $page->page()->locator($root.' [role="status"]:has(p):not(:has(p[aria-hidden="true"]))')->waitFor();
                }

                break;
            default:
                throw new LogicException("Add an Excubia fixture for {$scenario}.");
        }

        $parity->assertRendered($page->page(), $scenario, $root);

        return;
    }

    [$route, $readyText] = match ($scenario) {
        'users/list', 'users/invite' => ['users.index', 'Sam Reader'],
        'roles/list' => ['roles.index', RenderedUiParitySeeder::ROLE_NAME],
        'settings/general', 'settings/navigation' => ['project.edit', 'General'],
        'settings/localization' => ['project.localization.edit', 'Localization'],
    };
    if ($scenario === 'settings/general') {
        // The page shows whether the activity purge can run, which requires shared cache locks.
        config(['cache.default' => 'database']);
    }

    $page = $visitScreen($route)->waitForText($readyText);
    $root = 'main';
    $navigation = null;

    if ($scenario === 'users/invite') {
        // Excubia provisions instance accounts from this drawer.
        $page->page()->getByRole('button', ['name' => 'New user', 'exact' => true])->click();
        $root = '[role="dialog"]';
        $page->page()->locator($root)->waitFor();
    } elseif ($scenario === 'settings/navigation') {
        $root = $navigation = 'nav:has(a[aria-current="page"]):has(a[href="/settings/api-keys"])';
        $page->page()->locator($root)->waitFor();
    }

    $parity->assertRendered($page->page(), $scenario, $root, $navigation);
})->with(fn (): array => (new BrowserParityService(dirname(__DIR__, 2).'/qiick-standards.json'))->scenarios())
    ->with(getenv('QIICK_UI_PARITY_RECORD_DIR') === false ? ['light', 'dark'] : ['light']);
