import type { KeyboardEvent } from 'react';

export type ConnectedAppsTab = 'personal' | 'admin';

/**
 * Resolves the Connected apps tab from the current URL so reload, share and
 * back restore the selected view (settings.md Connected apps / ADR 0021).
 *
 * Only the exact `tab` query value `admin` selects the organisation grants
 * view; any other value or missing parameter falls back to personal.
 */
export function connectedAppsTabFromUrl(url: string): ConnectedAppsTab {
    const queryStart = url.indexOf('?');

    if (queryStart === -1) {
        return 'personal';
    }

    const hashStart = url.indexOf('#', queryStart);
    const query = url.slice(
        queryStart + 1,
        hashStart === -1 ? undefined : hashStart,
    );
    const params = new URLSearchParams(query);

    return params.get('tab') === 'admin' ? 'admin' : 'personal';
}

/**
 * Space must activate a Link-backed tab the same way Enter does. Radix selection
 * alone would change aria-selected without navigating (WAI-ARIA Tabs).
 */
export function activateLinkedTabOnSpace(
    event: KeyboardEvent<HTMLAnchorElement>,
): void {
    if (event.key !== ' ' && event.key !== 'Spacebar') {
        return;
    }

    event.preventDefault();
    event.currentTarget.click();
}
