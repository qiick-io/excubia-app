<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\StepUp\StepUpActionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
    public static function continueSecurityVisit(Request $request, bool $isPasskeyReload = false, #[\SensitiveParameter] ?string $proof = null): void
    {
        // The browser follows a redirect with the headers of the request it answers, so the visit
        // after a confirmed change carries that change's proof: no other tab can take its place.
        $request->session()->put(self::SECURITY_CONTINUATION, [
            'slot' => bin2hex(random_bytes(16)),
            'expires' => now()->getTimestamp() + self::SECURITY_CONTINUATION_SECONDS,
            'reload' => $isPasskeyReload,
            'proof' => $proof === null ? null : hash('sha256', $proof),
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
                'context' => StepUpActionService::RECENT[$request->route()?->getName()] ?? 'security.edit',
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
        $proof = $request->header(RequireIdentityConfirmationMiddleware::PROOF);
        $isExpected = (($continuation['reload'] ?? false) === true ? $isPasskeyReload : $requested === [])
            && (($continuation['proof'] ?? null) === null || (is_string($proof) && hash_equals($continuation['proof'], hash('sha256', $proof))));
        $isLive = ($continuation['expires'] ?? 0) > now()->getTimestamp();

        if (! $isLive || $isExpected) {
            $request->session()->forget(self::SECURITY_CONTINUATION);
        }

        // Session writes are not atomic: of two overlapping visits that read the slot, one claims it.
        return $isLive && $isExpected && is_string($continuation['slot'] ?? null)
            && Cache::add(self::SECURITY_CONTINUATION.':'.$continuation['slot'], true, self::SECURITY_CONTINUATION_SECONDS);
    }
}
