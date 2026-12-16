import type { ComponentProps } from 'react';
import type { StepUpDialog } from '@/components/step-up-dialog';
import { csrfHeaders } from '@/lib/browser-cookies';
import connectedApps from '@/routes/connected-apps';

type StepUpTransport = ComponentProps<typeof StepUpDialog>['transport'];
type StepUpAttempt = Awaited<ReturnType<StepUpTransport['begin']>>;

const PROVIDER_CONFIRMATION_TIMEOUT_MS = 300_000;

/** Leave the original form and Passport authorization token in their current tab. */
async function confirmWithProvider(
    start: () => Promise<StepUpAttempt>,
    signal: AbortSignal,
): Promise<StepUpAttempt> {
    const popup = window.open('about:blank', '_blank', 'popup');
    if (!popup) throw 422;
    popup.opener = null;

    try {
        const { attempt, redirect } = await start();
        if (!redirect || signal.aborted) throw 423;

        const channel = new BroadcastChannel(`mcp-oauth-step-up:${attempt}`);
        let timeout: ReturnType<typeof setTimeout> | undefined;
        let cancel: (() => void) | undefined;
        const completion = new Promise<void>((resolve, reject) => {
            channel.onmessage = ({ data, origin }) => {
                if (
                    origin === window.location.origin &&
                    typeof data === 'boolean'
                )
                    resolve();
            };
            cancel = () => reject(423);
            signal.addEventListener('abort', cancel, { once: true });
            timeout = setTimeout(cancel, PROVIDER_CONFIRMATION_TIMEOUT_MS);
        });

        try {
            popup.location.replace(redirect);
            await completion;
        } finally {
            clearTimeout(timeout);
            if (cancel) signal.removeEventListener('abort', cancel);
            channel.close();
        }

        // The channel is only a wake-up signal. Verify exchanges the server-held confirmation.
        return { attempt };
    } finally {
        popup.close();
    }
}

/** JSON keeps the package's 409 and 423 responses available to the invoking control. */
export function mcpOAuthRequest(
    url: string,
    options: Omit<RequestInit, 'headers'> & {
        headers?: Record<string, string>;
    } = {},
) {
    return fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...csrfHeaders(),
            ...options.headers,
        },
    });
}

export function mcpOAuthStepUpTransport(
    purpose: 'mcp-oauth.approve' | 'mcp-oauth.admin-revoke',
    target: string,
): StepUpTransport {
    async function request<Result>(data: object, signal: AbortSignal) {
        const response = await mcpOAuthRequest(connectedApps.confirm.url(), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ purpose, target, ...data }),
            signal,
        });

        if (!response.ok) {
            throw response.status;
        }

        return (await response.json()) as Result;
    }

    return {
        methods: async (canUsePasskey, signal) =>
            (
                await request<{
                    methods: Awaited<ReturnType<StepUpTransport['methods']>>;
                }>({ can_use_passkey: canUsePasskey }, signal)
            ).methods,
        begin: (method, _typedName, signal) =>
            method === 'identity_provider'
                ? confirmWithProvider(() => request({ method }, signal), signal)
                : request({ method }, signal),
        verify: (attempt, credentials, signal) =>
            request({ attempt, ...credentials }, signal),
        followProvider: () => undefined,
        problem: (error) => {
            switch (error) {
                case 401:
                case 419:
                    return 'session-ended';
                case 403:
                case 404:
                    return 'blocked';
                case 423:
                    return 'expired';
                case 429:
                    return 'throttled';
                default:
                    return 'invalid';
            }
        },
    };
}
