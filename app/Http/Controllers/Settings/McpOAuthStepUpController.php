<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Services\Mcp\McpOAuthGrantService;
use App\Services\Mcp\McpOAuthStepUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Issues confirmation challenges only for the signed-in user's live OAuth action. */
final class McpOAuthStepUpController
{
    public function __invoke(Request $request, McpOAuthStepUpService $stepUp, McpOAuthGrantService $grants): JsonResponse
    {
        $user = $stepUp->browserUser($request, $request->user());
        $purpose = $request->input('purpose');
        abort_unless(in_array($purpose, [McpOAuthStepUpService::APPROVE, McpOAuthStepUpService::ADMIN_REVOKE], true), 403);
        $input = $request->validate([
            'target' => ['required', 'string', 'max:128'],
            'method' => ['nullable', Rule::in(['passkey', 'password_and_totp', McpOAuthStepUpService::PROVIDER])],
            'attempt' => ['nullable', 'string', 'alpha_num:ascii', 'size:48'],
            'can_use_passkey' => ['sometimes', 'boolean'],
            'password' => ['nullable', 'string', 'max:1024'],
            'code' => ['nullable', 'string', 'digits:6'],
            'assertion' => ['nullable', 'array'],
        ]);
        $target = $request->string('target')->toString();
        if ($purpose === McpOAuthStepUpService::APPROVE) {
            $pending = $request->session()->get('authToken');
            abort_unless(is_string($pending) && hash_equals($pending, $target), 403);
        } else {
            [$organisation, $grant] = array_pad(explode('/', $target, 2), 2, '');
            abort_unless(Str::isUuid($organisation) && Str::isUuid($grant) && $grants->canManageOrganisation($user, $organisation), 403);
            $record = $grants->findInOrganisation($organisation, $grant);
            abort_if($record === null || $record->isRevoked, 404);
            abort_if($grants->isProtectedUser($record->userIdentifier), 403);
        }

        if (isset($input['attempt'])) {
            return response()->json($stepUp->verify($request, $user, $purpose, $target, $request->string('attempt')->toString(), $input));
        }
        if (isset($input['method'])) {
            return response()->json($stepUp->begin($request, $user, $purpose, $target, $request->string('method')->toString()));
        }

        return response()->json(['methods' => $stepUp->methods($user, $request->boolean('can_use_passkey'))]);
    }
}
