<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\RegisterBrowserSessionAction;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/** Drives the real password confirmation for tests whose subject is the operation after it. */
trait ConfirmsOrdinarySensitiveRequestsTrait
{
    private bool $confirmsOrdinarySensitiveRequests = false;

    public function confirmOrdinarySensitiveRequests(bool $enabled = true): void
    {
        $this->confirmsOrdinarySensitiveRequests = $enabled;
    }

    /** @param array<string, mixed> $server
     * @param  array<string, mixed>  $cookies
     * @return array{array<string, mixed>, array<string, mixed>}|null
     */
    private function confirmChallengedRequest(TestResponse $response, array $server, array $cookies): ?array
    {
        if (! $this->confirmsOrdinarySensitiveRequests) {
            return null;
        }

        $body = $response->baseResponse->getStatusCode() === 423 ? $response->json() : null;
        $context = is_array($body) && ($body['code'] ?? null) === 'identity_confirmation_required' ? $body['context'] : null;
        $request = $response->baseRequest;
        if (! is_string($context) || $request === null || ! $request->hasSession()) {
            return null;
        }

        $session = $request->session();
        $guard = Auth::guard('web');
        $identifier = $session->get($guard->getName());
        $user = $request->user('web') ?? (is_int($identifier) || is_string($identifier) ? User::query()->find($identifier) : null);
        if (! $user instanceof User) {
            return null;
        }

        if ((string) $identifier !== (string) $user->id) {
            $browser = app(RegisterBrowserSessionAction::class)->execute($user->id, now(), null, null, false);
            $session->put($guard->getName(), $user->id);
            $session->put(BrowserSession::SESSION_KEY, $browser->public_id);
            $session->save();
        }

        $name = config()->string('session.cookie');
        $cookie = $response->getCookie($name, false) ?? $response->getCookie('__Host-'.$name, false);
        if ($cookie !== null) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        $json = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        $start = $this->call('POST', route('access.step-up.begin'), cookies: $cookies, server: $json, content: json_encode([
            'context' => $context,
            'method' => 'password',
        ], JSON_THROW_ON_ERROR));

        if ($start->status() !== 200) {
            return null;
        }

        $typedName = $body['typed_name'] ?? null;
        $verified = $this->call('POST', route('access.step-up.verify'), cookies: $cookies, server: $json, content: json_encode([
            'attempt' => $start->json('attempt'),
            'password' => 'password',
            'typed_name' => $typedName,
        ], JSON_THROW_ON_ERROR));

        if ($verified->status() !== 200) {
            return null;
        }

        if (is_string($typedName)) {
            $server['HTTP_X_IDENTITY_CONFIRMATION_NAME'] = rawurlencode($typedName);
        }

        $server['HTTP_X_IDENTITY_CONFIRMATION'] = $verified->json('proof') ?? '';

        return [$server, $cookies];
    }
}
