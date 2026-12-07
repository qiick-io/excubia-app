<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\CreateApiKeyAction;
use App\Actions\RevokeApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListQueryRequest;
use App\Http\Requests\Settings\StoreApiKeyRequest;
use App\Http\Resources\ApiKeyResource;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeySecretOnceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Settings → API keys (#315, #351), personal: the signed-in user (web session) lists, creates,
 * rotates and revokes their own keys. A new or rotated secret is handed once through
 * {@see ApiKeySecretOnceService} (a session token for an encrypted cached payload) and flashed on the index response
 * so Inertia strips it from history.state. Unreachable over the `api_key` guard.
 */
class ApiKeyController extends Controller
{
    public function index(ListQueryRequest $request, ApiKeySecretOnceService $apiKeySecretOnce): Response
    {
        /** @var User $user */
        $user = $request->user('web');

        $trashed = $request->input('trashed', 'active');
        if (! in_array($trashed, ['active', 'trashed', 'all'], true)) {
            $trashed = 'active';
        }

        $query = ApiKey::query()->with(['owner', 'ownerPrincipal'])->where('owner_id', $user->id)->latest('id');

        $request->applySearch($query, ['name', 'key_prefix']);

        if ($trashed === 'trashed') {
            $query->whereNotNull('revoked_at');
        } elseif ($trashed === 'active') {
            $query->whereNull('revoked_at');
        }

        $totalKeys = $user->apiKeys()->count();

        $page = Inertia::render('settings/api-keys', [
            'apiKeys' => ApiKeyResource::collection($query->paginate($request->perPage())->withQueryString()),
            'scopes' => array_map(
                fn (ApiKeyScopeEnum $scope): string => $scope->value,
                ApiKeyScopeEnum::scopesCreatorMayGrant($user),
            ),
            'expiryDays' => [
                'default' => ApiKeyData::DEFAULT_EXPIRY_DAYS,
                'maximum' => config()->integer('api-keys.max_lifetime_days'),
            ],
            'filters' => [
                'search' => $request->search(),
                'trashed' => $trashed,
                'totalKeys' => $totalKeys,
            ],
        ]);

        // Only a full page visit takes the one-time secret (not a partial reload from another tab).
        $issued = $apiKeySecretOnce->isShowingRequest($request, 'settings/api-keys')
            ? $apiKeySecretOnce->pull($request->session())
            : null;

        return $apiKeySecretOnce->render($request, $page, 'issuedApiKey', $issued);
    }

    public function store(
        StoreApiKeyRequest $request,
        CreateApiKeyAction $createApiKey,
        ApiKeySecretOnceService $apiKeySecretOnce,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user('web');
        $apiKeyData = $request->apiKeyData();
        $plainSecret = $createApiKey->execute($user, $apiKeyData, $user);

        $apiKeySecretOnce->store(
            $request->session(),
            $plainSecret,
            $apiKeyData->name,
            'created',
        );

        return to_route('api-keys.index');
    }

    public function rotate(
        ApiKey $apiKey,
        RotateApiKeyAction $rotateApiKey,
        ApiKeySecretOnceService $apiKeySecretOnce,
    ): RedirectResponse {
        Gate::authorize('update', $apiKey);

        /** @var User $user */
        $user = request()->user('web');

        try {
            $plainSecret = $rotateApiKey->execute($apiKey, $user);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }

            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $exception->getMessage(),
            ]);

            return to_route('api-keys.index');
        }

        $apiKeySecretOnce->store(
            request()->session(),
            $plainSecret,
            $apiKey->name,
            'rotated',
            $apiKey->fresh()?->previous_key_valid_until?->toIso8601String(),
        );

        return to_route('api-keys.index');
    }

    public function destroy(ApiKey $apiKey, RevokeApiKeyAction $revokeApiKey): RedirectResponse
    {
        Gate::authorize('delete', $apiKey);

        /** @var User $user */
        $user = request()->user('web');

        $revokeApiKey->execute($apiKey, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('API key revoked.')]);

        // Keep the revoked row visible: the Active filter would hide it after redirect.
        $listQuery = ['trashed' => 'all'];
        $search = request()->query('search');

        if (is_string($search) && $search !== '') {
            $listQuery['search'] = $search;
        }

        return to_route('api-keys.index', $listQuery);
    }
}
