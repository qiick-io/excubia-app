<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Selects the signed-in member's team and binds the verified web actor
 * before any Access grant, role or resource operation.
 */
class BindWebAccessActorMiddleware
{
    public function __construct(private readonly TeamContextContract $teams) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $member = Auth::guard('web')->user();

        if (! $member instanceof User || ! $member->is_active) {
            return $next($request);
        }

        $context = app(AccessContext::class);
        $previousTeam = $this->teams->currentId();
        $membership = $member->organisation_id;
        $context->push(new ActorContextData(ActorKindEnum::WebSession, $member));

        // HTTP Basic at the reverse proxy is separate from application authentication.
        $authorization = $request->header('Authorization');
        $usesProxyBasic = is_string($authorization) && preg_match('~\ABasic[ \t]+[A-Za-z0-9+/]+={0,2}\z~iD', $authorization) === 1;
        if ($usesProxyBasic) {
            $request->headers->remove('Authorization');
        }

        try {
            if ($previousTeam !== $membership) {
                $this->teams->switchTo($membership);
            }

            return $next($request);
        } finally {
            if ($usesProxyBasic) {
                $request->headers->set('Authorization', $authorization);
            }
            if ($this->teams->currentId() !== $previousTeam) {
                $this->teams->switchTo($previousTeam);
            }

            $context->pop();
        }
    }
}
