<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\RevokeRecoveredAccountCredentialsAction;
use App\Models\BrowserSession;
use App\Models\User;
use App\Services\StepUp\StepUpActionService;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Reflector;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\StepUp\StepUpProtectionService;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/** Challenges browser writes, then consumes a proof around the existing route's mutation. */
final readonly class RequireIdentityConfirmationMiddleware
{
    public const string PROOF = 'X-Identity-Confirmation';

    /**
     * Routes whose action takes the access mutex of qiick/laravel-access.
     *
     * @var list<string>
     */
    private const array ACCESS_WRITES = ['users.*', 'groups.*', 'roles.*', 'permissions.sync', 'project-groups.*', 'profile.destroy'];

    /**
     * Routes whose form is validated before the confirmation is asked. The person's own email and
     * password changes are left out: their errors tell which addresses have an account, or whether
     * the current password is right.
     *
     * @var list<string>
     */
    private const array VALIDATED_FIRST = [
        'users.store', 'users.update', 'groups.store', 'groups.update', 'roles.store', 'roles.update',
        'projects.store', 'projects.update', 'project-groups.update', 'api-keys.store',
        'project.*', 'ai-settings.update', 'ai-tools.update',
    ];

    public const string CONFIRMED_METHOD = 'identity_confirmation.verified_method';

    public const string APPROVED_ACTION = 'identity_confirmation.approved_action';

    public function __construct(
        private StepUpProductContract $product,
        private StepUpActionService $actions,
        private StepUpProtectionService $protection,
        private StepUpService $stepUp,
        private Container $container,
        private RevokeRecoveredAccountCredentialsAction $revokeRecoveredCredentials,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $this->product->allowsBrowserSession($request)
            || $request->bearerToken() !== null || $request->headers->has('X-Api-Key')) {
            $this->product->audit($request, 'protected.caller_denied', null);
            abort(403);
        }

        if (! $this->actions->requiresProof($request, $user)) {
            if (! $request->routeIs('two-factor.*', 'projects.update')) {
                return $next($request);
            }

            $response = $this->actions->withoutProof($request, $user, fn (): Response => $next($request));
            if ($response !== null) {
                return $this->afterFactorChange($request, $response, null);
            }
        }

        $typedName = $request->header('X-Identity-Confirmation-Name');
        if (is_string($typedName)) {
            $request->merge(['typed_name' => rawurldecode($typedName)]);
        }

        $proof = $request->header(self::PROOF);
        if (is_string($proof) && preg_match('/\A[0-9a-f]{64}\z/D', $proof) === 1) {
            try {
                $enrollment = null;
                $apply = function (StepUpConfirmationData $confirmation) use ($request, $next, $user, &$enrollment): Response {
                    $request->attributes->set(self::CONFIRMED_METHOD, $confirmation->method);
                    $request->attributes->set(self::APPROVED_ACTION, $request->route()?->getName());

                    $roles = $this->actions->assignedRoles($request);
                    $response = $next($request);
                    $hasConflictStatus = $response->getStatusCode() === Response::HTTP_CONFLICT;
                    $isPendingRevocation = $hasConflictStatus
                        && $request->routeIs('connected-apps.destroy', 'mcp-oauth.admin.grants.destroy');
                    // Inertia sends the OAuth client redirect as 409. Commit the code before the client can exchange it.
                    $isConsentRedirect = $hasConflictStatus && $request->routeIs('passport.authorizations.approve')
                        && $response->headers->has('X-Inertia-Location');
                    if (! $isPendingRevocation && ! $isConsentRedirect && ($response->isClientError() || $response->isServerError() || ($response->exception ?? null) !== null)) {
                        throw new HttpResponseException($response);
                    }

                    // The binding is locked on MySQL and PostgreSQL and SQLite has one writer: this refuses
                    // the assignment if a role write path changed a bound definition without that lock.
                    if ($this->actions->assignedRoles($request) !== $roles) {
                        throw new HttpException(Response::HTTP_LOCKED);
                    }

                    if ($request->routeIs('passkey.store') && $request->boolean('replace_lost_passkey') && $response->isSuccessful()) {
                        $currentSession = $request->session()->get(BrowserSession::SESSION_KEY);
                        $this->revokeRecoveredCredentials->revokeKeysAndSessions($user, $user, is_string($currentSession) ? $currentSession : null);
                        $user->getConnection()->afterCommit(fn () => $this->revokeRecoveredCredentials->revokeOAuthGrants($user, actor: $user));
                    }

                    if ($request->routeIs('two-factor.enable')) {
                        $enrollment = $this->actions->pendingEnrollment($user, $confirmation->verifiedAt);
                    }

                    return $response;
                };
                $sessionId = $request->session()->getId();

                // A refused proof changes nothing, so its audit entry commits and the refusal is raised afterwards.
                $outcome = DB::transaction(function () use ($request, $proof, $apply, $user, $sessionId): Response|HttpException {
                    // An access write takes this mutex first and its rows after. Taking it before the
                    // proof locks the roles, groups and memberships it is bound to keeps that order.
                    if ($request->routeIs(self::ACCESS_WRITES)) {
                        AccessAuthorityLockService::acquire(DB::connection(), shouldAdvance: false);
                    }

                    try {
                        $response = $this->protection->consume($request, $proof, $apply);
                    } catch (HttpException $refusal) {
                        return $refusal->getStatusCode() === Response::HTTP_LOCKED && ! $request->attributes->has(self::APPROVED_ACTION)
                            ? $refusal
                            : throw $refusal;
                    }

                    // The package saves the account's confirmations from the copy it read before the
                    // action ran, which undoes what a sign-out during the action removed: end them again.
                    if (! Auth::guard('web')->check()) {
                        $this->stepUp->invalidateSession((string) $user->id, $sessionId);
                    }

                    return $response;
                });

                if ($outcome instanceof HttpException) {
                    throw $outcome;
                }

                // Allowances are published once the change is committed, never for one that rolls back.
                if ($enrollment !== null) {
                    $this->actions->beginEnrollment($request, $enrollment);
                }

                return $this->afterFactorChange($request, $outcome, $proof);
            } catch (Throwable $exception) {
                if ($exception instanceof HttpResponseException) {
                    return $exception->getResponse();
                }

                if (! $exception instanceof HttpException || $exception->getStatusCode() !== 423) {
                    throw $exception;
                }
            }
        }

        $action = $this->actions->resolve($request, $user, null);
        abort_if($action === null, 403);
        $this->validateDraft($request);

        return response()->json([
            'code' => 'identity_confirmation_required',
            'context' => $this->actions->remember($request, $user, $action),
            'purpose' => $action->purpose,
            'typed_name' => $action->typedName,
        ], 423)->header('Cache-Control', 'no-store');
    }

    /**
     * Refuses a form with errors before asking who is there, so a corrected draft needs one
     * confirmation. The caller already passed the action's policy.
     */
    private function validateDraft(Request $request): void
    {
        if (! $request->routeIs(self::VALIDATED_FIRST)) {
            return;
        }

        foreach ($request->route()?->signatureParameters(['subClass' => FormRequest::class]) ?? [] as $parameter) {
            /** @var class-string<FormRequest> $class */
            $class = Reflector::getParameterClassName($parameter);
            $form = $class::createFrom($request, new $class);
            // The proof is bound to the draft as sent: what the form request normalises stays in its copy.
            $form->setJson(clone $request->json());
            $form->setContainer($this->container)->setRedirector($this->container->make(Redirector::class))->validateResolved();
        }
    }

    /** A factor change invalidates existing confirmations: let the request the browser sends next reach Security. */
    private function afterFactorChange(Request $request, Response $response, #[\SensitiveParameter] ?string $proof): Response
    {
        if ($request->routeIs('passkey.store') && $response->isSuccessful()) {
            RequireRecentIdentityMiddleware::continueSecurityVisit($request, isPasskeyReload: true);
        } elseif ($request->routeIs('user-password.update', 'two-factor.enable', 'two-factor.confirm', 'two-factor.disable', 'two-factor.regenerate-recovery-codes', 'passkey.destroy')
            && $response->isRedirection()
            && parse_url((string) $response->headers->get('Location'), PHP_URL_PATH) === route('security.edit', absolute: false)) {
            RequireRecentIdentityMiddleware::continueSecurityVisit($request, proof: $proof);
        }

        return $response;
    }
}
