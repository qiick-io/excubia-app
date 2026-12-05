<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Account → Connected apps: apps that hold access to the signed-in account.
 *
 * Excubia does not yet adopt qiick/laravel-mcp-oauth (#589), so the page shows the
 * standard empty state until that package wires real grants.
 */
class ConnectedAppsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('settings/connected-apps', [
            'connectedApps' => [],
        ]);
    }
}
