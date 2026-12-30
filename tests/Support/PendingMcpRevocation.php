<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Mcp\McpOAuthGrantService;
use Qiick\McpOAuth\Actions\RevokeConnectedAppAction;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Services\ConnectedAppsService;

/** Interrupt completion after the public revocation action has claimed the grant. */
function holdTestMcpRevocation(ApiKey $key, User $owner, RevocationReasonEnum $reason): void
{
    $store = app(McpOAuthGrantService::class);
    $grant = $store->find($key->public_id);
    expect($grant)->not->toBeNull();

    $interrupted = Mockery::mock(GrantStoreContract::class);
    $hasReadGrant = false;
    $interrupted->allows('find')->with($key->public_id)->andReturnUsing(function () use ($grant, &$hasReadGrant) {
        if ($hasReadGrant) {
            throw new RuntimeException('Grant storage unavailable');
        }

        $hasReadGrant = true;

        return $grant;
    });
    $interrupted->allows('bindingKey')->with($grant)->andReturn($key->public_id);

    app()->instance(McpOAuthGrantService::class, $interrupted);

    try {
        $action = app(RevokeConnectedAppAction::class);
        expect(fn () => $reason === RevocationReasonEnum::User
            ? $action->execute($grant, $owner)
            : $action->revokeAfterAccountSecurityChange($grant, $reason))
            ->toThrow(RuntimeException::class, 'Grant storage unavailable');
    } finally {
        app()->instance(McpOAuthGrantService::class, $store);
    }

    expect(app(ConnectedAppsService::class)->pendingRevocationsOf([$key->public_id]))->toBe([$key->public_id]);
}
