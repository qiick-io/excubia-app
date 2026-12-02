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

        try {
            if ($previousTeam !== $membership) {
                $this->teams->switchTo($membership);
            }

            return $next($request);
        } finally {
            if ($this->teams->currentId() !== $previousTeam) {
                $this->teams->switchTo($previousTeam);
            }

            $context->pop();
        }
    }
}
