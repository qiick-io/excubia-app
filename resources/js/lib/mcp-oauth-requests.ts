import { csrfHeaders } from '@/lib/browser-cookies';
import { identityFetch } from '@/lib/identity-confirmation';

/** JSON keeps the package's pending-revocation status available to its caller. */
export function mcpOAuthRequest(
    url: string,
    options: Omit<RequestInit, 'headers'> & {
        headers?: Record<string, string>;
    } = {},
) {
    return identityFetch(url, {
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
