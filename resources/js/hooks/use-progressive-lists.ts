import { useCallback, useEffect, useRef, useState } from 'react';
import type {
    ProgressiveLoadButtonProps,
    ProgressiveLoadState,
} from '@/components/admin/progressive-load-button';

/** One cursor page of a server list: its rows, the next cursor and the list's total. */
export type CursorList<Row> = {
    data: Row[];
    next: string | null;
    total: number;
};

type CursorLists<Rows extends Record<string, unknown[]>> = {
    [List in keyof Rows]: CursorList<Rows[List][number]>;
};

/**
 * Bounded lists that load their further cursor pages on demand, one page at a time, with the
 * status (loaded of total, loaded at) in the page's ProgressiveLoadButton instead of extra lines.
 * The first pages come with the page props; a click loads the rest until the user stops, and
 * once everything is in, a click refreshes the page.
 */
export function useProgressiveLists<Rows extends Record<string, unknown[]>>(
    initial: CursorLists<Rows> | null,
    pageUrl: (list: keyof Rows & string, cursor: string) => string,
    onRefresh: () => void,
): {
    rows: Rows | null;
    button: Omit<ProgressiveLoadButtonProps, 'variant' | 'className'> | null;
} {
    const [lists, setLists] = useState(initial);
    const [state, setState] = useState<ProgressiveLoadState>('loaded');
    const [loadedAt, setLoadedAt] = useState(() => new Date());
    const abort = useRef<AbortController | null>(null);

    // New page props (a reload, a delete) replace what was loaded.
    useEffect(() => {
        abort.current?.abort();
        setLists(initial);
        setState('loaded');
        setLoadedAt(new Date());
    }, [initial]);

    useEffect(() => () => abort.current?.abort(), []);

    const onStop = useCallback(() => {
        abort.current?.abort();
        setState('loaded');
    }, []);

    const onLoad = useCallback(async () => {
        if (lists === null) {
            return;
        }

        const pending = (Object.keys(lists) as (keyof Rows & string)[]).filter(
            (list) => lists[list].next !== null,
        );

        if (pending.length === 0) {
            onRefresh();

            return;
        }

        const controller = new AbortController();
        abort.current = controller;
        setState('loading');
        let current = lists;

        try {
            for (const list of pending) {
                let cursor = current[list].next;

                while (cursor !== null && !controller.signal.aborted) {
                    const response = await fetch(pageUrl(list, cursor), {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        credentials: 'same-origin',
                        signal: controller.signal,
                    });

                    if (!response.ok) {
                        throw new Error(String(response.status));
                    }

                    const page = (await response.json()) as CursorList<
                        Rows[typeof list][number]
                    >;
                    current = {
                        ...current,
                        [list]: {
                            data: [...current[list].data, ...page.data],
                            next: page.next,
                            total: page.total,
                        },
                    };
                    cursor = page.next;
                    setLists(current);
                }
            }
        } catch {
            // Stopped or failed: keep what arrived; the button offers the next load.
        } finally {
            if (abort.current === controller) {
                abort.current = null;
                setState('loaded');
                setLoadedAt(new Date());
            }
        }
    }, [lists, pageUrl, onRefresh]);

    if (lists === null) {
        return { rows: null, button: null };
    }

    const names = Object.keys(lists) as (keyof Rows & string)[];
    const rows = Object.fromEntries(
        names.map((list) => [list, lists[list].data]),
    ) as Rows;

    return {
        rows,
        button: {
            state,
            loaded: names.reduce(
                (sum, list) => sum + lists[list].data.length,
                0,
            ),
            total: names.reduce((sum, list) => sum + lists[list].total, 0),
            loadedAt,
            onLoad: () => void onLoad(),
            onStop,
        },
    };
}
