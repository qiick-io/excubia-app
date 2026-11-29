import { Check, Clock, ListFilter, Search, X } from 'lucide-react';
import {
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
    useSyncExternalStore,
} from 'react';
import type { RefObject } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import {
    FieldStep,
    FilterValueEditor,
    SavedViewsMenu,
    TimeRangeMenu,
    TimeRangePanel,
    timeRangeLabel,
} from '@/components/admin/filter-bar-fields';
import type {
    FilterBarTimeRange,
    FilterBarView,
} from '@/components/admin/filter-bar-fields';
import { RemovableBadge } from '@/components/removable-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
    DrawerTrigger,
} from '@/components/ui/drawer';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverAnchor,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    activeFilters,
    defaultFilterValues,
    formatWireDate,
    isFilterActive,
    optionLabel,
} from '@/lib/filter-bar';
import type {
    FilterDefinition,
    FilterValue,
    FilterValues,
    OptionLabels,
} from '@/lib/filter-bar';
import { cn } from '@/lib/utils';

export type {
    FilterBarTimePreset,
    FilterBarTimeRange,
    FilterBarView,
} from '@/components/admin/filter-bar-fields';

export type FilterBarProps = {
    /** The product's saved views: a dropdown first in the row, with counts. */
    views?: FilterBarView[];
    /** The view whose filters match the URL; none reads "Custom". */
    activeViewId?: string;
    search: string;
    onSearchChange: (value: string) => void;
    searchPlaceholder: string;
    searchMaxLength?: number;
    filters?: FilterDefinition[];
    values?: FilterValues;
    /** Called with every filter's next value; turn it into a visit with `filterValuesToParams`. */
    onValuesChange?: (values: FilterValues) => void;
    timeRange?: FilterBarTimeRange;
    /** The column / view menu, last in the row (a `DropdownMenu` with a text label). */
    viewMenu?: ReactNode;
    selectedCount?: number;
    onClearSelection?: () => void;
    bulkActions?: ReactNode;
    className?: string;
};

/** The time range's pseudo field in the phone sheet, which lists it with the filters. */
const TIME_RANGE_FIELD = '__time-range';

const NARROW_QUERY = '(max-width: 639px)';

function subscribeToNarrowScreen(onChange: () => void): () => void {
    const query = window.matchMedia(NARROW_QUERY);
    query.addEventListener('change', onChange);

    return () => query.removeEventListener('change', onChange);
}

/** Below Tailwind `sm` (640px) the Filters button opens a bottom sheet instead of a popover. */
function useIsNarrowScreen(): boolean {
    return useSyncExternalStore(
        subscribeToNarrowScreen,
        () => window.matchMedia(NARROW_QUERY).matches,
        () => false,
    );
}

/** Below this bar width the time range moves into the Filters menu (a card, a split view). */
const COMPACT_WIDTH = 640;

/**
 * Whether the bar itself is narrower than {@link COMPACT_WIDTH}, measured before paint and on
 * every resize: the viewport says nothing about a bar inside a narrow card.
 */
function useIsCompact(element: RefObject<HTMLElement | null>): boolean {
    const [isCompact, setIsCompact] = useState(false);

    useLayoutEffect(() => {
        const bar = element.current;

        if (!bar) {
            return;
        }

        const measure = (): void =>
            setIsCompact(
                bar.clientWidth > 0 && bar.clientWidth < COMPACT_WIDTH,
            );
        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);
        observer.observe(bar);

        return () => observer.disconnect();
    }, [element]);

    return isCompact;
}

/**
 * The compact filter bar of a list page (docs/list-page.md, "Filter bar"): ONE row of
 * controls in a fixed order the product cannot change: the saved views dropdown ("Unresolved
 * 9", "Custom" once the filters are edited), the search (the only growing element), a Filters
 * button, one time range dropdown and an optional view menu;
 * the active filters as removable chips on a line of their own, only while there are any,
 * with "Clear all". The Filters button opens a searchable menu: pick a field, then its
 * values. Below 640px the row is views, search and Filters, which opens a bottom sheet with
 * every field and the time range; the chips scroll sideways. Never a wrapping row of buttons,
 * whatever the language or the number of filters.
 *
 * Controlled and server-driven: the product declares the filters, owns their values (parse
 * them with `parseFilterValues`) and turns changes into a visit (`useFilterBarVisit`). While
 * rows are selected the row becomes the selection bar.
 *
 * @param props - See {@link FilterBarProps}.
 */
export function FilterBar({
    views,
    activeViewId,
    search,
    onSearchChange,
    searchPlaceholder,
    searchMaxLength = 255,
    filters = [],
    values = {},
    onValuesChange,
    timeRange,
    viewMenu,
    selectedCount = 0,
    onClearSelection,
    bulkActions,
    className,
}: FilterBarProps) {
    const { t } = useTranslation();
    const isNarrow = useIsNarrowScreen();
    const barRef = useRef<HTMLDivElement>(null);
    const isCompact = useIsCompact(barRef);
    // A Map kept for the component's life; picking an option adds its label.
    const [labels] = useState<OptionLabels>(() => new Map());
    const active = activeFilters(filters, values);
    const hasSelection = selectedCount > 0;

    const setValue = (key: string, value: FilterValue | undefined): void => {
        onValuesChange?.({ ...values, [key]: value });
    };
    const removeFilter = (key: string): void =>
        setValue(key, defaultFilterValues(filters)[key]);
    const clearAll = (): void =>
        onValuesChange?.({ ...values, ...resetValues(filters, active) });

    const menu = {
        filters,
        values,
        labels: labels,
        onValueChange: setValue,
        activeCount: active.length,
    };

    return (
        <div
            ref={barRef}
            data-slot="filter-bar"
            className={cn('flex min-w-0 flex-1 flex-col gap-2', className)}
        >
            <div className="flex min-w-0 flex-nowrap items-center gap-2">
                {hasSelection ? (
                    <>
                        <Button
                            type="button"
                            variant="ghost"
                            className="shrink-0"
                            onClick={onClearSelection}
                        >
                            <X className="size-4" aria-hidden="true" />
                            {t('common.selectedCount', {
                                count: selectedCount,
                            })}
                        </Button>
                        {bulkActions ? (
                            <div className="flex min-w-0 flex-1 flex-nowrap items-center gap-2 overflow-x-auto">
                                {bulkActions}
                            </div>
                        ) : null}
                    </>
                ) : (
                    <>
                        {views && views.length > 0 ? (
                            <SavedViewsMenu
                                views={views}
                                activeViewId={activeViewId}
                            />
                        ) : null}
                        <div className="relative min-w-20 flex-1">
                            <Search
                                className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Input
                                type="search"
                                value={search}
                                onChange={(event) =>
                                    onSearchChange(event.target.value)
                                }
                                placeholder={searchPlaceholder}
                                aria-label={searchPlaceholder}
                                maxLength={searchMaxLength}
                                className="pl-8"
                            />
                        </div>
                        {isNarrow ? (
                            filters.length > 0 || timeRange ? (
                                <FilterSheet
                                    {...menu}
                                    timeRange={timeRange}
                                    onClearAll={
                                        active.length > 0 ? clearAll : undefined
                                    }
                                />
                            ) : null
                        ) : (
                            <>
                                {filters.length > 0 ||
                                (timeRange && isCompact) ? (
                                    <FilterPopover
                                        {...menu}
                                        timeRange={
                                            isCompact ? timeRange : undefined
                                        }
                                    />
                                ) : null}
                                {timeRange && !isCompact ? (
                                    <TimeRangeMenu timeRange={timeRange} />
                                ) : null}
                            </>
                        )}
                        {viewMenu}
                    </>
                )}
            </div>
            {active.length > 0 && !hasSelection ? (
                <div
                    role="group"
                    aria-label={t('filterBar.activeFilters')}
                    className="-m-1 flex min-w-0 flex-nowrap items-center gap-2 overflow-x-auto p-1 sm:flex-wrap sm:overflow-visible"
                >
                    {active.map((definition) => (
                        <FilterChip
                            key={definition.key}
                            definition={definition}
                            value={values[definition.key]}
                            labels={labels}
                            onRemove={() => removeFilter(definition.key)}
                        />
                    ))}
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="shrink-0"
                        onClick={clearAll}
                    >
                        {t('filterBar.clearAll')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

/** The given filters back at their defaults. */
function resetValues(
    filters: FilterDefinition[],
    toReset: FilterDefinition[],
): FilterValues {
    const defaults = defaultFilterValues(filters);

    return Object.fromEntries(
        toReset.map((definition) => [definition.key, defaults[definition.key]]),
    );
}

/** Each filter's value as chip text, without the field name. */
function useFilterValueText(): (
    definition: FilterDefinition,
    value: FilterValue | undefined,
    labels: OptionLabels,
) => string {
    const { t, i18n } = useTranslation();

    return (definition, value, labels) => {
        if (value === undefined || typeof value === 'boolean') {
            return '';
        }

        if (Array.isArray(value)) {
            return value.length > 2
                ? t('common.selectedCount', { count: value.length })
                : value
                      .map((item) => optionLabel(definition, item, labels))
                      .join(', ');
        }

        if (typeof value === 'object') {
            const format = (bound: string): string =>
                definition.type === 'dateRange'
                    ? formatWireDate(bound, i18n.language)
                    : bound;

            if (value.to === '') {
                return t('filterBar.atLeast', { value: format(value.from) });
            }

            if (value.from === '') {
                return t('filterBar.atMost', { value: format(value.to) });
            }

            return t('filterBar.between', {
                from: format(value.from),
                to: format(value.to),
            });
        }

        return definition.type === 'select'
            ? optionLabel(definition, value, labels)
            : value;
    };
}

function FilterChip({
    definition,
    value,
    labels,
    onRemove,
}: {
    definition: FilterDefinition;
    value: FilterValue | undefined;
    labels: OptionLabels;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const valueText = useFilterValueText()(definition, value, labels);

    return (
        <span className="shrink-0">
            <RemovableBadge
                removeLabel={t('filterBar.remove', {
                    filter: valueText
                        ? `${definition.label}: ${valueText}`
                        : definition.label,
                })}
                onRemove={onRemove}
            >
                {valueText ? (
                    <>
                        <span className="text-muted-foreground">
                            {definition.label}:
                        </span>
                        <span className="max-w-48 truncate">{valueText}</span>
                    </>
                ) : (
                    definition.label
                )}
            </RemovableBadge>
        </span>
    );
}

type FilterMenuProps = {
    filters: FilterDefinition[];
    values: FilterValues;
    labels: OptionLabels;
    onValueChange: (key: string, value: FilterValue | undefined) => void;
    activeCount: number;
};

/** The Filters button: outline, `ListFilter` icon, the active count as a badge. */
function FiltersButton({
    activeCount,
    ...props
}: ComponentProps<typeof Button> & { activeCount: number }) {
    const { t } = useTranslation();

    return (
        <Button type="button" variant="outline" className="shrink-0" {...props}>
            <ListFilter className="size-4" aria-hidden="true" />
            {t('filterBar.filters')}
            {activeCount > 0 ? (
                <Badge variant="secondary" className="h-5 px-1.5 tabular-nums">
                    <span aria-hidden="true">{activeCount}</span>
                    <span className="sr-only">
                        {t('filterBar.activeCount', { count: activeCount })}
                    </span>
                </Badge>
            ) : null}
        </Button>
    );
}

/** Desktop: the field list and the value step in one popover under the Filters button. */
function FilterPopover({
    timeRange,
    ...props
}: FilterMenuProps & { timeRange?: FilterBarTimeRange }) {
    const [isOpen, setIsOpen] = useState(false);
    const [fieldKey, setFieldKey] = useState<string | null>(null);

    return (
        <Popover
            open={isOpen}
            onOpenChange={(isNextOpen) => {
                setIsOpen(isNextOpen);
                setFieldKey(null);
            }}
        >
            <div className="relative shrink-0">
                <PopoverTrigger asChild>
                    <FiltersButton activeCount={props.activeCount} />
                </PopoverTrigger>
                {/* The count badge changes the button's width while the menu is open; a
                    zero-size anchor on its stable right edge keeps the popover from
                    re-measuring in a ResizeObserver loop. */}
                <PopoverAnchor className="absolute right-0 bottom-0" />
            </div>
            <PopoverContent align="end" className="w-72 p-0">
                <FilterMenuSteps
                    {...props}
                    timeRange={timeRange}
                    fieldKey={fieldKey}
                    onFieldKeyChange={setFieldKey}
                    onDone={() => setIsOpen(false)}
                />
            </PopoverContent>
        </Popover>
    );
}

/** Phones: every field, the time range included, in a bottom sheet with Clear all and Done. */
function FilterSheet({
    timeRange,
    onClearAll,
    ...props
}: FilterMenuProps & {
    timeRange?: FilterBarTimeRange;
    onClearAll?: () => void;
}) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const [fieldKey, setFieldKey] = useState<string | null>(null);

    return (
        <Drawer
            direction="bottom"
            open={isOpen}
            onOpenChange={(isNextOpen) => {
                setIsOpen(isNextOpen);
                setFieldKey(null);
            }}
        >
            <DrawerTrigger asChild>
                <FiltersButton activeCount={props.activeCount} />
            </DrawerTrigger>
            <DrawerContent className="inset-x-0 bottom-0 h-auto max-h-[85dvh] rounded-t-xl">
                <DrawerHeader>
                    <DrawerTitle className="text-base">
                        {t('filterBar.filters')}
                    </DrawerTitle>
                    <DrawerDescription className="sr-only">
                        {t('filterBar.sheetDescription')}
                    </DrawerDescription>
                </DrawerHeader>
                <DrawerBody className="p-0">
                    <FilterMenuSteps
                        {...props}
                        timeRange={timeRange}
                        fieldKey={fieldKey}
                        onFieldKeyChange={setFieldKey}
                        onDone={() => setFieldKey(null)}
                    />
                </DrawerBody>
                <DrawerFooter className="flex-row justify-end">
                    {onClearAll ? (
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onClearAll}
                        >
                            {t('filterBar.clearAll')}
                        </Button>
                    ) : null}
                    <Button type="button" onClick={() => setIsOpen(false)}>
                        {t('filterBar.done')}
                    </Button>
                </DrawerFooter>
            </DrawerContent>
        </Drawer>
    );
}

type FilterMenuStepProps = FilterMenuProps & {
    timeRange?: FilterBarTimeRange;
    fieldKey: string | null;
    onFieldKeyChange: (key: string | null) => void;
    onDone: () => void;
};

/**
 * Step 1 lists the fields (searchable; a boolean toggles right there), step 2 edits the
 * picked field's value, with a Back button. Each step focuses its first control, so the
 * keyboard never lands on a control that just disappeared.
 */
function FilterMenuSteps(props: FilterMenuStepProps) {
    const stepRef = useRef<HTMLDivElement>(null);
    const { fieldKey } = props;

    // Each step starts on its first field, so focus never stays on a control that is gone.
    useEffect(() => {
        stepRef.current
            ?.querySelector<HTMLElement>(
                'input, [data-slot="filter-step-body"] button',
            )
            ?.focus();
    }, [fieldKey]);

    return (
        <div ref={stepRef}>
            <FilterMenuStep {...props} />
        </div>
    );
}

function FilterMenuStep({
    filters,
    values,
    labels,
    onValueChange,
    timeRange,
    fieldKey,
    onFieldKeyChange,
    onDone,
}: FilterMenuStepProps) {
    const { t } = useTranslation();
    const valueText = useFilterValueText();
    const definition = filters.find((filter) => filter.key === fieldKey);

    if (fieldKey === TIME_RANGE_FIELD && timeRange) {
        return (
            <FieldStep
                title={t('filterBar.timeRange')}
                onBack={() => onFieldKeyChange(null)}
            >
                <TimeRangePanel timeRange={timeRange} onDone={onDone} />
            </FieldStep>
        );
    }

    if (definition) {
        return (
            <FieldStep
                title={definition.label}
                onBack={() => onFieldKeyChange(null)}
            >
                <FilterValueEditor
                    definition={definition}
                    value={values[definition.key]}
                    labels={labels}
                    onChange={(value) => onValueChange(definition.key, value)}
                    onDone={onDone}
                />
            </FieldStep>
        );
    }

    return (
        <Command
            loop
            className="bg-transparent"
            label={t('filterBar.filterBy')}
        >
            <CommandInput placeholder={t('filterBar.filterBy')} />
            <CommandList>
                <CommandEmpty>{t('common.noResults')}</CommandEmpty>
                <CommandGroup>
                    {timeRange ? (
                        <CommandItem
                            value={TIME_RANGE_FIELD}
                            keywords={[t('filterBar.timeRange')]}
                            onSelect={() => onFieldKeyChange(TIME_RANGE_FIELD)}
                        >
                            <Clock aria-hidden="true" />
                            <span className="flex-1">
                                {t('filterBar.timeRange')}
                            </span>
                            <span className="truncate text-xs text-muted-foreground">
                                {timeRangeLabel(timeRange)}
                            </span>
                        </CommandItem>
                    ) : null}
                    {filters.map((filter) => {
                        const value = values[filter.key];
                        const isActive = isFilterActive(filter, value);

                        return (
                            <CommandItem
                                key={filter.key}
                                value={filter.key}
                                keywords={[filter.label]}
                                onSelect={() => {
                                    if (filter.type === 'boolean') {
                                        onValueChange(filter.key, !value);
                                        onDone();

                                        return;
                                    }

                                    onFieldKeyChange(filter.key);
                                }}
                            >
                                {filter.icon ? (
                                    <filter.icon aria-hidden="true" />
                                ) : null}
                                <span className="flex-1">{filter.label}</span>
                                {filter.type === 'boolean' ? (
                                    isActive ? (
                                        <Check aria-hidden="true" />
                                    ) : null
                                ) : (
                                    <span className="max-w-32 truncate text-xs text-muted-foreground">
                                        {valueText(filter, value, labels)}
                                    </span>
                                )}
                            </CommandItem>
                        );
                    })}
                </CommandGroup>
            </CommandList>
        </Command>
    );
}
