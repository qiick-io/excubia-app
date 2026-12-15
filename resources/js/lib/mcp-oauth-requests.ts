import type { ComponentProps } from 'react';
import type { StepUpDialog } from '@/components/step-up-dialog';
import { csrfHeaders } from '@/lib/browser-cookies';
import connectedApps from '@/routes/connected-apps';

type StepUpTransport = ComponentProps<typeof StepUpDialog>['transport'];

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
        begin: (method, _typedName, signal) => request({ method }, signal),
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
