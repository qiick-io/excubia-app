<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Qiick\Access\StepUp\StepUpProtectionService;
use Symfony\Component\HttpFoundation\Response;

/** Keeps the named page redirect while interactive callers get the shared dialog challenge. */
final readonly class RequireRecentIdentityMiddleware
{
    public const string SECURITY_CONTINUATION = 'identity_confirmation.security_continuation';

    /** Covers the redirect or reload that follows a factor change, never a later visit. */
    private const int SECURITY_CONTINUATION_SECONDS = 10;

    /**
     * The props the Security page reloads after it adds a passkey.
     *
     * @var list<string>
     */
    private const array PASSKEY_RELOAD_PROPS = ['passkeys', 'sessionTerminationOfferKey'];

    public function __construct(private StepUpProtectionService $protection) {}

    /**
     * A factor change ends the confirmation that opened Security. Allow the one request the
     * browser sends next: the page the change redirects to, or the reload after a new passkey.
     */
    public static function continueSecurityVisit(Request $request, bool $isPasskeyReload = false): void
    {
        $request->session()->put(self::SECURITY_CONTINUATION, [
            'expires' => now()->getTimestamp() + self::SECURITY_CONTINUATION_SECONDS,
            'reload' => $isPasskeyReload,
        ]);
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->protection->hasRecentConfirmation($request) || $this->continuesSecurityVisit($request)) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->headers->has('X-Inertia')) {
            return response()->json([
                'code' => 'identity_confirmation_required',
                'context' => 'recent',
                'purpose' => $request->route()?->getName(),
            ], 423)->header('Cache-Control', 'no-store');
        }

        $request->session()->put('url.intended', '/'.ltrim($request->getRequestUri(), '/'));

        return to_route('password.confirm')->header('Cache-Control', 'no-store');
    }

    /** Single use, and only for the kind of request the change is followed by: any other visit is challenged. */
    private function continuesSecurityVisit(Request $request): bool
    {
        $continuation = $request->session()->get(self::SECURITY_CONTINUATION);
        if (! $request->routeIs('security.edit') || ! is_array($continuation)) {
            return false;
        }

        $requested = array_filter(explode(',', (string) $request->header('X-Inertia-Partial-Data')));
        $isPasskeyReload = $requested !== [] && array_diff($requested, self::PASSKEY_RELOAD_PROPS) === []
            && $request->header('X-Inertia-Partial-Component') === 'settings/security';
        $isExpected = ($continuation['reload'] ?? false) === true ? $isPasskeyReload : $requested === [];
        $isLive = ($continuation['expires'] ?? 0) > now()->getTimestamp();

        if (! $isLive || $isExpected) {
            $request->session()->forget(self::SECURITY_CONTINUATION);
        }

        return $isLive && $isExpected;
    }
}
