# 0013. Internally scrolling card tables keep a sticky header

- Status: Accepted
- Date: 2026-12-16
- Deciders: the maintainer

## Context

The runtime Routes card nested `DataTable`/`TablePanel` inside `CardTableScroll`. `TablePanel`'s overflow ancestors broke CSS sticky, so the header scrolled away while Slow queries (plain `Table` in `CardTableScroll`) stayed pinned. The Servers card used a bare `overflow-auto` wrapper without sticky styles.

## Decision

Follow the fleet rule in app-ui: internally scrolling tables keep a sticky header. Card tables use `CardTableScroll`; `DataTable` inside that box passes `isEmbedded` so it skips `TablePanel`. List pages keep the default `TablePanel` scroller.

## Alternatives rejected

- Removing `CardTableScroll` and giving `DataTable` a `max-h-*` only: sticky background would be `bg-background` on a card surface.
- Hand-building the Routes table without `DataTable`: loses shared sort headers.

## Consequences

Runtime Routes and Servers match other card tables. Browser coverage scrolls Routes and Slow queries and asserts the header stays pinned. Product adopts the shared rule; registry pin can drop the local `isEmbedded` override once app-ui ships it.

## Links

- Fleet ADR: [app-ui docs/adr/0001-internally-scrolling-tables-sticky-header.md](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0001-internally-scrolling-tables-sticky-header.md)
- Pattern: app-ui `docs/dashboard.md` — Internally scrolling tables
