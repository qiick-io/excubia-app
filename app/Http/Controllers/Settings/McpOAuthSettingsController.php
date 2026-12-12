<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\UpdateMcpCimdSettingAction;
use App\Http\Requests\Settings\UpdateMcpCimdSettingRequest;
use App\Models\User;
use App\Services\Mcp\McpOAuthSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Qiick\McpOAuth\Actions\SwitchMcpOAuthAction;
use Qiick\McpOAuth\Exceptions\McpOAuthCannotBeEnabledException;

final class McpOAuthSettingsController
{
    public function __invoke(Request $request, SwitchMcpOAuthAction $switch, McpOAuthSettingsService $settings): RedirectResponse
    {
        $request->validate(['isEnabled' => ['required', 'boolean']]);

        try {
            $switch->execute($request->boolean('isEnabled'), $request->user(), $settings->persist(...));
        } catch (McpOAuthCannotBeEnabledException $exception) {
            throw ValidationException::withMessages(['isEnabled' => $exception->getMessage()]);
        }

        return back();
    }

    public function updateCimd(UpdateMcpCimdSettingRequest $request, UpdateMcpCimdSettingAction $action): RedirectResponse
    {
        $administrator = $request->user();
        abort_unless($administrator instanceof User, 403);
        $action->execute($request->boolean('isEnabled'), $administrator);

        return back();
    }
}
