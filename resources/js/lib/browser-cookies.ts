import { Passkeys } from '@laravel/passkeys';

/** Matches the wire name selected by the server for this document. */
export function browserCookieName(name: string): string {
    const prefix =
        typeof document === 'undefined'
            ? ''
            : (document.documentElement.dataset.cookiePrefix ?? '');

    return `${prefix}${name}`;
}

/** Writes an appearance preference for the server to apply before paint. */
export function setBrowserPreferenceCookie(
    name: string,
    value: string,
    maxAge = 365 * 24 * 60 * 60,
): void {
    if (typeof document === 'undefined') {
        return;
    }

    const wireName = browserCookieName(name);
    const secure = wireName.startsWith('__Host-') ? ';Secure' : '';
    document.cookie = `${wireName}=${encodeURIComponent(value)};Path=/;Max-Age=${maxAge};SameSite=Lax${secure}`;
}

/** Laravel accepts its encrypted XSRF cookie using the original header name. */
export function csrfHeaders(): Record<string, string> {
    const prefix = `${browserCookieName('XSRF-TOKEN')}=`;
    const cookie = document.cookie
        .split(';')
        .map((entry) => entry.trim())
        .find((entry) => entry.startsWith(prefix));

    if (cookie) {
        return {
            'X-XSRF-TOKEN': decodeURIComponent(cookie.slice(prefix.length)),
        };
    }

    const metaToken = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute('content');

    return metaToken ? { 'X-CSRF-TOKEN': metaToken } : {};
}

/** Passkeys reads the legacy cookie name, so give each ceremony the current token. */
export function configurePasskeysCsrf(): void {
    if (browserCookieName('XSRF-TOKEN') === 'XSRF-TOKEN') {
        return;
    }

    Passkeys.configure({
        fetch: {
            headers: {
                'X-Host-XSRF-TOKEN': csrfHeaders()['X-XSRF-TOKEN'] ?? '',
            },
        },
    });
}
