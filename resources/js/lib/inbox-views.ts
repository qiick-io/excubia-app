import { locationPageUrl } from '@/lib/admin-query-params';

/**
 * Shared by the inbox lists (#276, app-ui optional pattern `inbox-list`): the Exceptions and
 * Findings tabs keep their filters in the URL, so a saved view is a link.
 */

/** The query keys an inbox list owns; a saved view replaces all of them. */
const INBOX_FILTER_KEYS = [
    'status',
    'assigned',
    'new',
    'exception',
    'finding',
    'dismissal_kind',
    'search',
    'assignee',
    'severity',
    'category',
    'check',
    'page',
];

/**
 * The URL of a saved view: the current page with its time range, and only the view's own
 * filters. Opening it is an Inertia visit, so the list starts from those filters.
 */
export function savedViewHref(filters: Record<string, string>): string {
    const url = new URL(
        locationPageUrl() || window.location.href,
        window.location.origin,
    );

    for (const key of INBOX_FILTER_KEYS) {
        url.searchParams.delete(key);
    }

    for (const [key, value] of Object.entries(filters)) {
        url.searchParams.set(key, value);
    }

    return `${url.pathname}${url.search}`;
}
