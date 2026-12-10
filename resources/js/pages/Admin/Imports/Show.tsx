import { router, useForm } from '@inertiajs/react';
import {
    BookOpen,
    ChevronRight,
    Lock,
    Search,
    Sparkles,
    Tag,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import {
    apply as applyBatch,
    reject as rejectBatch,
    updateItem,
    updateItems,
} from '@/actions/App/Http/Controllers/Admin/ImportBatchController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { PagePanel } from '@/components/page-panel';
import { SeoHead } from '@/components/seo-head';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Combobox,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
    ComboboxList,
} from '@/components/ui/combobox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatNpr } from '@/lib/currency';
import { cn } from '@/lib/utils';
import { formatCredits } from '@/lib/wallet-credits';

type Option = { id: number; label: string };

type ProductOption = Option & { type: string };

type ItemPayload = {
    name: string;
    cost_credits: string;
    in_stock: boolean;
    product?: {
        title: string;
        type: string;
        description: string | null;
        seo_title?: string | null;
        seo_description?: string | null;
        category_slugs?: string[];
        /** Declared in the file and missing here: created when this product is approved. */
        new_categories?: {
            slug: string;
            name: string;
            type: string | null;
        }[];
    };
    variant?: {
        name: string;
        validity_months?: number | null;
        details: string | null;
        hidden_description: string | null;
    };
    guide?: { title: string; content: string } | null;
    previous?: {
        name?: string;
        cost_credits?: string;
        in_stock?: boolean;
    };
    /** How review consolidation grouped this item with the other waiting items. */
    consolidation?: {
        role:
            | 'product'
            | 'variant'
            | 'link'
            | 'duplicate'
            | 'cheaper'
            | 'undecided';
        product: string;
        note: string | null;
    };
    /** The AI's proposal, when AI enrichment wrote this item's listing. */
    ai?: {
        decision: string;
        target: string | null;
        note: string | null;
        model: string | null;
    };
};

const consolidationLabel: Record<string, (product: string) => string> = {
    product: (product) => `New product “${product}”; its other plans join it`,
    variant: (product) => `Variant of “${product}”`,
    link: (product) => `Existing variant of “${product}”`,
    duplicate: () => 'Duplicate of a cheaper offer from this supplier',
    cheaper: () => 'Cheaper duplicate from this supplier',
    undecided: (product) => `Grouped under “${product}”`,
};

const aiDecisionLabel: Record<string, string> = {
    link: 'link to an existing variant',
    new_variant: 'add as a new variant',
    new_product: 'create a new product',
    linked: 'already linked',
    ignored: 'skipped before',
    sold_out: 'sold out',
};

type Item = {
    id: number;
    kind: 'new' | 'changed' | 'missing';
    kind_label: string;
    key: string;
    payload: ItemPayload;
    suggestions: Option[];
    decision: string | null;
    target_product_id: number | null;
    target_variant_id: number | null;
    manual_npr_per_credit: string | null;
    status: 'pending' | 'applied' | 'skipped';
    is_sold_out: boolean;
    error: string | null;
    quote: {
        selling_price_npr: number | null;
        total_cost_npr: number | null;
        warning: string | null;
    } | null;
};

type Props = {
    batch: {
        id: number;
        supplier_name: string;
        source_label: string;
        status: 'pending' | 'applied' | 'rejected';
        status_label: string;
    };
    items: Item[];
    variantOptions: Option[];
    productOptions: ProductOption[];
    decisions: { value: string; label: string }[];
};

type Confirming =
    | { action: 'apply-all' }
    | { action: 'apply-selected'; itemIds: number[] }
    | { action: 'reject' };

const NEW_DECISIONS = ['link', 'new_variant', 'new_product', 'skip'];
const SOLD_OUT_DECISIONS = ['link', 'skip'];
const CHANGE_DECISIONS = ['apply', 'skip'];

/** Linking needs a different variant per item, so it is never a bulk choice. */
const BULK_EXCLUDED_DECISIONS = ['link'];

function allowedDecisions(item: Item): string[] {
    if (item.kind !== 'new') {
        return CHANGE_DECISIONS;
    }

    return item.is_sold_out ? SOLD_OUT_DECISIONS : NEW_DECISIONS;
}

function isDecided(item: Item): boolean {
    return item.status === 'pending' && item.decision !== null;
}

type ReviewState = 'waiting' | 'decided' | 'applied' | 'skipped';

/** Where an item stands in the review, as its corner pill shows it. */
function reviewState(item: Item): ReviewState {
    if (item.status !== 'pending') {
        return item.status;
    }

    return item.decision === null ? 'waiting' : 'decided';
}

const REVIEW_STATE_LABELS: Record<ReviewState, string> = {
    waiting: 'Waiting',
    decided: 'Decided',
    applied: 'Applied',
    skipped: 'Skipped',
};

type Filters = {
    search: string;
    kind: 'all' | Item['kind'];
    state: 'all' | ReviewState;
};

const NO_FILTERS: Filters = { search: '', kind: 'all', state: 'all' };

function matchesFilters(item: Item, filters: Filters): boolean {
    if (filters.kind !== 'all' && item.kind !== filters.kind) {
        return false;
    }

    if (filters.state !== 'all' && reviewState(item) !== filters.state) {
        return false;
    }

    const needle = filters.search.trim().toLowerCase();

    return (
        needle === '' ||
        [item.payload.name, item.key, item.payload.product?.title ?? '']
            .join(' ')
            .toLowerCase()
            .includes(needle)
    );
}

/** Narrow the cards by name, kind and review state. */
function FilterBar({
    items,
    filters,
    visibleCount,
    onChange,
}: {
    items: Item[];
    filters: Filters;
    visibleCount: number;
    onChange: (filters: Filters) => void;
}) {
    const kindCounts = new Map<string, { label: string; count: number }>();
    const stateCounts = new Map<ReviewState, number>();

    for (const item of items) {
        const kind = kindCounts.get(item.kind);
        kindCounts.set(item.kind, {
            label: item.kind_label,
            count: (kind?.count ?? 0) + 1,
        });
        stateCounts.set(
            reviewState(item),
            (stateCounts.get(reviewState(item)) ?? 0) + 1,
        );
    }

    const isFiltered =
        filters.search !== '' ||
        filters.kind !== 'all' ||
        filters.state !== 'all';

    return (
        <div className="flex flex-col gap-2 md:flex-row md:flex-wrap md:items-center">
            <div className="relative w-full md:w-72">
                <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                    type="search"
                    className="pl-8"
                    placeholder="Search name or key"
                    aria-label="Search items by name or key"
                    value={filters.search}
                    onChange={(event) =>
                        onChange({ ...filters, search: event.target.value })
                    }
                />
            </div>

            <Select
                value={filters.kind}
                onValueChange={(kind) =>
                    onChange({ ...filters, kind: kind as Filters['kind'] })
                }
            >
                <SelectTrigger
                    className="w-full md:w-44"
                    aria-label="Filter by kind"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="all">All kinds</SelectItem>
                    {[...kindCounts].map(([kind, { label, count }]) => (
                        <SelectItem key={kind} value={kind}>
                            {label} ({count})
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>

            <Select
                value={filters.state}
                onValueChange={(state) =>
                    onChange({ ...filters, state: state as Filters['state'] })
                }
            >
                <SelectTrigger
                    className="w-full md:w-44"
                    aria-label="Filter by review state"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="all">All states</SelectItem>
                    {(Object.keys(REVIEW_STATE_LABELS) as ReviewState[])
                        .filter((state) => stateCounts.has(state))
                        .map((state) => (
                            <SelectItem key={state} value={state}>
                                {REVIEW_STATE_LABELS[state]} (
                                {stateCounts.get(state)})
                            </SelectItem>
                        ))}
                </SelectContent>
            </Select>

            {isFiltered && (
                <>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => onChange(NO_FILTERS)}
                    >
                        Clear filters
                    </Button>
                    <span className="text-sm text-muted-foreground tabular-nums">
                        Showing {visibleCount} of {items.length}
                    </span>
                </>
            )}
        </div>
    );
}

/** The pill in a card's corner: where the item stands in the review. */
function StatusBadge({ item }: { item: Item }) {
    if (item.status === 'applied') {
        return <Badge variant="success">Applied</Badge>;
    }

    if (item.status === 'skipped') {
        return <Badge variant="neutral">Skipped</Badge>;
    }

    return isDecided(item) ? (
        <Badge variant="info">Decided</Badge>
    ) : (
        <Badge variant="warning">Waiting</Badge>
    );
}

/** What the supplier lists now, with the old value where it changed. */
function SupplierSummary({ item }: { item: Item }) {
    const { payload } = item;
    const previous = payload.previous ?? {};

    return (
        <div className="grid min-w-0 gap-1">
            <h3 className="text-base leading-snug font-medium break-words">
                {payload.name}
            </h3>
            {previous.name && previous.name !== payload.name && (
                <div className="text-xs break-words text-muted-foreground line-through">
                    {previous.name}
                </div>
            )}
            <div className="text-xs text-muted-foreground tabular-nums">
                {formatCredits(payload.cost_credits)} credits
                {previous.cost_credits &&
                    previous.cost_credits !== payload.cost_credits &&
                    ` (was ${formatCredits(previous.cost_credits)})`}
                {' · '}
                {payload.in_stock ? 'in stock' : 'out of stock'}
            </div>
            {payload.consolidation && (
                <p className="text-xs break-words text-muted-foreground">
                    <span className="font-medium text-foreground">
                        Grouping:
                    </span>{' '}
                    {consolidationLabel[payload.consolidation.role]?.(
                        payload.consolidation.product,
                    )}
                    {payload.consolidation.note &&
                        `. ${payload.consolidation.note}`}
                </p>
            )}
            {payload.ai && (
                <p className="text-xs break-words text-muted-foreground">
                    <span className="font-medium text-foreground">AI:</span>{' '}
                    {aiDecisionLabel[payload.ai.decision] ??
                        payload.ai.decision}
                    {payload.ai.target && ` (${payload.ai.target})`}
                    {payload.ai.note && `. ${payload.ai.note}`}
                </p>
            )}
        </div>
    );
}

/** The selling price the supplier's pricing rule gives, or why it cannot. */
function QuoteSummary({ quote }: { quote: Item['quote'] }) {
    if (!quote) {
        return null;
    }

    if (quote.selling_price_npr === null) {
        return <p className="text-sm text-destructive">{quote.warning}</p>;
    }

    return (
        <div className="flex items-baseline justify-between gap-3 rounded-lg bg-muted/60 px-3 py-2 tabular-nums">
            <div>
                <div className="text-xs text-muted-foreground">
                    Would sell at
                </div>
                <div className="font-semibold">
                    {formatNpr(quote.selling_price_npr)}
                </div>
            </div>
            <div className="text-right">
                <div className="text-xs text-muted-foreground">Cost</div>
                <div className="text-sm">
                    {formatNpr(quote.total_cost_npr ?? 0)}
                </div>
            </div>
        </div>
    );
}

/**
 * The product and variant a new item would become, as the agent wrote them:
 * one line on the card, the whole listing in a dialog.
 */
function ProposedListing({ payload }: { payload: ItemPayload }) {
    const { product, variant, guide } = payload;

    if (!product) {
        return null;
    }

    return (
        <Dialog>
            <DialogTrigger asChild>
                <button
                    type="button"
                    className="group flex w-full items-center gap-3 rounded-lg border bg-muted/30 px-3 py-2.5 text-left transition-colors hover:border-border-strong hover:bg-muted/60 focus-visible:ring-[3px] focus-visible:ring-ring/40 focus-visible:outline-none"
                >
                    <span className="grid size-8 shrink-0 place-items-center rounded-md bg-background text-muted-foreground shadow-xs group-hover:text-foreground">
                        <Sparkles className="size-4" />
                    </span>
                    <span className="grid min-w-0 flex-1">
                        <span className="text-xs text-muted-foreground">
                            Proposed listing
                        </span>
                        <span className="truncate text-sm font-medium">
                            {product.title}
                            {variant?.name && (
                                <span className="font-normal text-muted-foreground">
                                    {' · '}
                                    {variant.name}
                                </span>
                            )}
                        </span>
                    </span>
                    <ChevronRight className="size-4 shrink-0 text-muted-foreground transition-transform group-hover:translate-x-0.5" />
                </button>
            </DialogTrigger>
            <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant="neutral" className="capitalize">
                            {product.type ?? 'digital'}
                        </Badge>
                        {variant?.validity_months && (
                            <Badge variant="info">
                                {variant.validity_months}{' '}
                                {variant.validity_months === 1
                                    ? 'month'
                                    : 'months'}
                            </Badge>
                        )}
                        {guide && <Badge variant="warning">Draft guide</Badge>}
                    </div>
                    <DialogTitle className="text-xl leading-tight">
                        {product.title}
                    </DialogTitle>
                    {variant?.name && (
                        <DialogDescription>{variant.name}</DialogDescription>
                    )}
                </DialogHeader>

                <div className="grid gap-6 text-sm break-words">
                    <ListingSection title="Storefront">
                        {product.description && (
                            <p className="leading-relaxed">
                                {product.description}
                            </p>
                        )}
                        {variant?.details && (
                            <p className="rounded-md bg-muted/60 px-3 py-2 text-muted-foreground">
                                {variant.details}
                            </p>
                        )}
                        {!!product.category_slugs?.length && (
                            <div className="flex flex-wrap gap-1.5">
                                {product.category_slugs.map((slug) => {
                                    const created =
                                        product.new_categories?.find(
                                            (category) =>
                                                category.slug === slug,
                                        );

                                    return (
                                        <Badge
                                            key={slug}
                                            variant={
                                                created ? 'info' : 'neutral'
                                            }
                                            title={
                                                created
                                                    ? 'Created when this product is approved'
                                                    : undefined
                                            }
                                        >
                                            <Tag />
                                            {created
                                                ? `${created.name} · new`
                                                : slug}
                                        </Badge>
                                    );
                                })}
                            </div>
                        )}
                    </ListingSection>

                    {(product.seo_title || product.seo_description) && (
                        <ListingSection title="Search preview">
                            <div className="grid gap-1 rounded-lg border px-4 py-3">
                                <span className="text-xs text-muted-foreground">
                                    kharidai.com › products
                                </span>
                                <span className="text-base leading-snug font-medium text-info">
                                    {product.seo_title ?? product.title}
                                </span>
                                {product.seo_description && (
                                    <span className="text-muted-foreground">
                                        {product.seo_description}
                                    </span>
                                )}
                            </div>
                            <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground tabular-nums">
                                {product.seo_title && (
                                    <LengthHint
                                        label="Title"
                                        length={product.seo_title.length}
                                        min={50}
                                        max={60}
                                    />
                                )}
                                {product.seo_description && (
                                    <LengthHint
                                        label="Description"
                                        length={product.seo_description.length}
                                        min={140}
                                        max={160}
                                    />
                                )}
                            </div>
                        </ListingSection>
                    )}

                    {variant?.hidden_description && (
                        <ListingSection title="Members only">
                            <div className="flex gap-3 rounded-lg border border-dashed px-4 py-3">
                                <Lock className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                <p className="whitespace-pre-line">
                                    {variant.hidden_description}
                                </p>
                            </div>
                        </ListingSection>
                    )}

                    {guide && (
                        <ListingSection title="Draft guide">
                            <div className="grid gap-2 rounded-lg bg-muted/40 px-4 py-3">
                                <p className="flex items-center gap-2 font-medium">
                                    <BookOpen className="size-4 text-muted-foreground" />
                                    {guide.title}
                                </p>
                                <p className="whitespace-pre-line text-muted-foreground">
                                    {guide.content}
                                </p>
                            </div>
                        </ListingSection>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}

function ListingSection({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="grid gap-2.5">
            <h3 className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                {title}
            </h3>
            {children}
        </section>
    );
}

/** A length against its search-snippet target, flagged when outside it. */
function LengthHint({
    label,
    length,
    min,
    max,
}: {
    label: string;
    length: number;
    min: number;
    max: number;
}) {
    const isInRange = length >= min && length <= max;

    return (
        <span className={cn(!isInRange && 'text-warning')}>
            {label} {length} chars (aim {min}–{max})
        </span>
    );
}

/**
 * A searchable list of the products a new variant can join. Only products of
 * the type the items propose are offered, so a supplier's digital items are
 * not added to a physical product or a service by mistake. Items of mixed
 * types offer every product.
 */
function ProductPicker({
    options,
    types,
    value,
    onChange,
    className,
    label,
}: {
    options: ProductOption[];
    types: string[];
    value: string;
    onChange: (id: string) => void;
    className?: string;
    label: string;
}) {
    const itemTypes = new Set(types);
    const matching =
        itemTypes.size === 1
            ? options.filter((option) => itemTypes.has(option.type))
            : options;
    const selected =
        options.find((option) => String(option.id) === value) ?? null;

    return (
        <Combobox
            items={matching}
            value={selected}
            onValueChange={(option: ProductOption | null) =>
                onChange(option ? String(option.id) : '')
            }
            itemToStringLabel={(option: ProductOption) => option.label}
            isItemEqualToValue={(a: ProductOption, b: ProductOption) =>
                a.id === b.id
            }
        >
            <ComboboxInput
                className={className}
                placeholder="Search products..."
                aria-label={label}
                showClear={selected !== null}
            />
            <ComboboxContent>
                <ComboboxEmpty>No products found.</ComboboxEmpty>
                <ComboboxList>
                    {(option: ProductOption) => (
                        <ComboboxItem key={option.id} value={option}>
                            {option.label}
                        </ComboboxItem>
                    )}
                </ComboboxList>
            </ComboboxContent>
        </Combobox>
    );
}

function DecisionForm({
    batchId,
    item,
    variantOptions,
    productOptions,
    decisions,
    onApply,
    applying,
}: {
    batchId: number;
    item: Item;
    variantOptions: Option[];
    productOptions: ProductOption[];
    decisions: Props['decisions'];
    onApply: () => void;
    applying: boolean;
}) {
    const form = useForm({
        decision: item.decision ?? '',
        target_variant_id: item.target_variant_id?.toString() ?? '',
        target_product_id: item.target_product_id?.toString() ?? '',
        manual_npr_per_credit: item.manual_npr_per_credit ?? '',
    });

    const allowed = allowedDecisions(item);
    const isSaved = item.decision !== null;
    const canApply = isSaved && !form.isDirty;
    const suggestedIds = new Set(item.suggestions.map((option) => option.id));

    return (
        <form
            className="grid gap-2"
            onSubmit={(event) => {
                event.preventDefault();
                form.patch(updateItem.url({ import: batchId, item: item.id }), {
                    preserveScroll: true,
                    onSuccess: () => form.setDefaults(),
                });
            }}
        >
            <Select
                value={form.data.decision}
                onValueChange={(value) =>
                    form.setData('decision', String(value))
                }
            >
                <SelectTrigger
                    className="w-full"
                    aria-label={`Decision for ${item.payload.name}`}
                >
                    <SelectValue placeholder="Choose what to do" />
                </SelectTrigger>
                <SelectContent>
                    {decisions
                        .filter((decision) => allowed.includes(decision.value))
                        .map((decision) => (
                            <SelectItem
                                key={decision.value}
                                value={decision.value}
                            >
                                {decision.label}
                            </SelectItem>
                        ))}
                </SelectContent>
            </Select>

            {form.data.decision === 'link' && (
                <Select
                    value={form.data.target_variant_id}
                    onValueChange={(value) =>
                        form.setData('target_variant_id', String(value))
                    }
                >
                    <SelectTrigger
                        className="w-full"
                        aria-label="Variant to link to"
                    >
                        <SelectValue placeholder="Choose a variant" />
                    </SelectTrigger>
                    <SelectContent>
                        {item.suggestions.length > 0 && (
                            <SelectGroup>
                                <SelectLabel>Suggested</SelectLabel>
                                {item.suggestions.map((option) => (
                                    <SelectItem
                                        key={option.id}
                                        value={String(option.id)}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectGroup>
                        )}
                        <SelectGroup>
                            <SelectLabel>All variants</SelectLabel>
                            {variantOptions
                                .filter(
                                    (option) => !suggestedIds.has(option.id),
                                )
                                .map((option) => (
                                    <SelectItem
                                        key={option.id}
                                        value={String(option.id)}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                        </SelectGroup>
                    </SelectContent>
                </Select>
            )}

            {form.data.decision === 'new_variant' && (
                <ProductPicker
                    options={productOptions}
                    types={[item.payload.product?.type ?? 'digital']}
                    value={form.data.target_product_id}
                    onChange={(id) => form.setData('target_product_id', id)}
                    className="w-full"
                    label="Product to add the variant to"
                />
            )}

            {form.data.decision === 'new_variant' &&
                form.data.target_product_id === '' &&
                item.payload.product && (
                    <p className="text-xs text-muted-foreground">
                        No catalog product chosen: it becomes a variant of the
                        new product “{item.payload.product.title}”, created by
                        whichever of its items is approved first.
                    </p>
                )}

            {item.is_sold_out && (
                <p className="text-xs text-muted-foreground">
                    Sold out at the supplier, so it cannot be added to the
                    catalog until a scan or upload shows it back in stock.
                </p>
            )}

            {form.data.decision === 'new_product' && (
                <p className="text-xs text-muted-foreground">
                    Plans in this batch with the same proposed product title
                    become variants of one new product.
                </p>
            )}

            {(form.data.decision === 'new_variant' ||
                form.data.decision === 'new_product') && (
                <Input
                    inputMode="decimal"
                    placeholder="Manual Rs. per credit (optional)"
                    aria-label="Manual rupees per credit"
                    value={form.data.manual_npr_per_credit}
                    onChange={(event) =>
                        form.setData(
                            'manual_npr_per_credit',
                            event.target.value,
                        )
                    }
                />
            )}

            {Object.values(form.errors).map((error) => (
                <div key={error} className="text-sm text-destructive">
                    {error}
                </div>
            ))}

            <div className="grid grid-cols-2 gap-2">
                <Button
                    type="submit"
                    size="sm"
                    variant="outline"
                    disabled={
                        form.processing ||
                        form.data.decision === '' ||
                        (isSaved && !form.isDirty)
                    }
                >
                    {isSaved && !form.isDirty
                        ? 'Decision saved'
                        : 'Save decision'}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    disabled={!canApply || applying}
                    onClick={onApply}
                    aria-label={`Apply ${item.payload.name}`}
                >
                    Apply
                </Button>
            </div>
        </form>
    );
}

/**
 * The selection bar: tick waiting cards, give them one decision, then apply
 * the ones that are decided. Only decisions every ticked item allows, and that
 * need no per-item target, are offered.
 */
function BulkActions({
    batchId,
    selectedItems,
    waitingItems,
    productOptions,
    decisions,
    onSelect,
    onApply,
}: {
    batchId: number;
    selectedItems: Item[];
    waitingItems: Item[];
    productOptions: ProductOption[];
    decisions: Props['decisions'];
    onSelect: (ids: number[]) => void;
    onApply: (ids: number[]) => void;
}) {
    const form = useForm({
        decision: '',
        target_product_id: '',
        manual_npr_per_credit: '',
    });

    const bulkDecisions = useMemo(() => {
        if (selectedItems.length === 0) {
            return [];
        }

        return decisions.filter(
            (decision) =>
                !BULK_EXCLUDED_DECISIONS.includes(decision.value) &&
                selectedItems.every((item) =>
                    allowedDecisions(item).includes(decision.value),
                ),
        );
    }, [decisions, selectedItems]);

    const chosenDecision = bulkDecisions.some(
        (decision) => decision.value === form.data.decision,
    )
        ? form.data.decision
        : '';
    const decidedSelected = selectedItems.filter(isDecided);
    const allSelected =
        waitingItems.length > 0 && selectedItems.length === waitingItems.length;
    const undecidedIds = waitingItems
        .filter((item) => item.decision === null)
        .map((item) => item.id);

    return (
        <div className="grid gap-3 rounded-xl border bg-card p-4 shadow-sm">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <label className="flex items-center gap-2 text-sm font-medium">
                    <Checkbox
                        checked={
                            allSelected
                                ? true
                                : selectedItems.length > 0
                                  ? 'indeterminate'
                                  : false
                        }
                        onCheckedChange={() =>
                            onSelect(
                                allSelected
                                    ? []
                                    : waitingItems.map((item) => item.id),
                            )
                        }
                        aria-label="Select all waiting items"
                    />
                    {selectedItems.length > 0
                        ? `${selectedItems.length} of ${waitingItems.length} selected`
                        : `Select all ${waitingItems.length} waiting`}
                </label>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={undecidedIds.length === 0}
                    onClick={() => onSelect(undecidedIds)}
                >
                    Select undecided ({undecidedIds.length})
                </Button>
                {selectedItems.length > 0 && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => onSelect([])}
                    >
                        Clear
                    </Button>
                )}
            </div>

            <form
                className="flex flex-col gap-2 md:flex-row md:flex-wrap md:items-start"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.transform((data) => ({
                        ...data,
                        decision: chosenDecision,
                        item_ids: selectedItems.map((item) => item.id),
                    }));
                    form.patch(updateItems.url(batchId), {
                        preserveScroll: true,
                        onSuccess: () => form.reset(),
                    });
                }}
            >
                <Select
                    value={chosenDecision}
                    onValueChange={(value) =>
                        form.setData('decision', String(value))
                    }
                    disabled={bulkDecisions.length === 0}
                >
                    <SelectTrigger
                        className="w-full md:w-56"
                        aria-label="Decision for selected items"
                    >
                        <SelectValue
                            placeholder={
                                selectedItems.length === 0
                                    ? 'Select items first'
                                    : bulkDecisions.length === 0
                                      ? 'No shared decision'
                                      : 'Decision for selected'
                            }
                        />
                    </SelectTrigger>
                    <SelectContent>
                        {bulkDecisions.map((decision) => (
                            <SelectItem
                                key={decision.value}
                                value={decision.value}
                            >
                                {decision.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>

                {chosenDecision === 'new_variant' && (
                    <ProductPicker
                        options={productOptions}
                        types={selectedItems.map(
                            (item) => item.payload.product?.type ?? 'digital',
                        )}
                        value={form.data.target_product_id}
                        onChange={(id) => form.setData('target_product_id', id)}
                        className="w-full md:w-64"
                        label="Product to add the selected variants to"
                    />
                )}

                {(chosenDecision === 'new_variant' ||
                    chosenDecision === 'new_product') && (
                    <Input
                        className="w-full md:w-56"
                        inputMode="decimal"
                        placeholder="Manual Rs. per credit (optional)"
                        aria-label="Manual rupees per credit for selected items"
                        value={form.data.manual_npr_per_credit}
                        onChange={(event) =>
                            form.setData(
                                'manual_npr_per_credit',
                                event.target.value,
                            )
                        }
                    />
                )}

                <Button
                    type="submit"
                    variant="outline"
                    disabled={
                        form.processing ||
                        selectedItems.length === 0 ||
                        chosenDecision === ''
                    }
                >
                    Set decision
                    {selectedItems.length > 0 && ` (${selectedItems.length})`}
                </Button>
                <Button
                    type="button"
                    disabled={decidedSelected.length === 0}
                    onClick={() =>
                        onApply(decidedSelected.map((item) => item.id))
                    }
                >
                    Apply selected
                    {decidedSelected.length > 0 &&
                        ` (${decidedSelected.length})`}
                </Button>
            </form>

            {chosenDecision === 'new_product' && (
                <p className="text-xs text-muted-foreground">
                    Plans with the same proposed product title become variants
                    of one new product.
                </p>
            )}

            {Object.values(form.errors).map((error) => (
                <div key={error} className="text-sm text-destructive">
                    {error}
                </div>
            ))}
        </div>
    );
}

/** New items are good news, changes are worth a look, gone ones need one. */
const ITEM_KIND_VARIANTS = {
    new: 'success',
    changed: 'info',
    missing: 'warning',
} as const;

export default function ImportShow({
    batch,
    items,
    variantOptions,
    productOptions,
    decisions,
}: Props) {
    const [confirming, setConfirming] = useState<Confirming | null>(null);
    const [applyingItemId, setApplyingItemId] = useState<number | null>(null);
    const [selection, setSelection] = useState<Set<number>>(new Set());
    const [filters, setFilters] = useState<Filters>(NO_FILTERS);
    const isPending = batch.status === 'pending';

    const waitingItems = useMemo(
        () => items.filter((item) => item.status === 'pending'),
        [items],
    );
    const visibleItems = useMemo(
        () => items.filter((item) => matchesFilters(item, filters)),
        [items, filters],
    );
    // Bulk actions reach only the cards the filters leave on screen.
    const visibleWaitingItems = useMemo(
        () => visibleItems.filter((item) => item.status === 'pending'),
        [visibleItems],
    );
    // Ticks on items applied since are dropped; ticks a filter hides sit out
    // of bulk actions and come back when the filter is cleared.
    const selectedItems = useMemo(
        () => visibleWaitingItems.filter((item) => selection.has(item.id)),
        [visibleWaitingItems, selection],
    );
    const decidedCount = items.filter(isDecided).length;
    const doneCount = items.length - waitingItems.length;

    const toggle = (id: number) =>
        setSelection((current) => {
            const next = new Set(current);

            if (!next.delete(id)) {
                next.add(id);
            }

            return next;
        });

    const apply = (itemIds?: number[], onFinish?: () => void) =>
        router.post(
            applyBatch.url(batch.id),
            itemIds ? { item_ids: itemIds } : {},
            { preserveScroll: true, onFinish },
        );

    return (
        <>
            <SeoHead title={`Import batch #${batch.id}`} />

            <PagePanel
                eyebrow="Imports"
                title={`Batch #${batch.id} · ${batch.supplier_name}`}
                description={`${batch.source_label} · ${batch.status_label}. New products are created hidden; add images and categories, then publish.`}
                variant="transparent"
                actions={
                    isPending && (
                        <div className="flex gap-2">
                            <Button
                                variant="outline"
                                onClick={() =>
                                    setConfirming({ action: 'reject' })
                                }
                            >
                                Reject
                            </Button>
                            <Button
                                disabled={decidedCount === 0}
                                onClick={() =>
                                    setConfirming({ action: 'apply-all' })
                                }
                            >
                                Apply all decided
                                {decidedCount > 0 && ` (${decidedCount})`}
                            </Button>
                        </div>
                    )
                }
            >
                <div className="grid gap-4">
                    <p className="text-sm text-muted-foreground tabular-nums">
                        {items.length} items · {waitingItems.length} waiting
                        {decidedCount > 0 &&
                            ` (${decidedCount} decided)`} · {doneCount} done
                    </p>

                    {items.length > 1 && (
                        <FilterBar
                            items={items}
                            filters={filters}
                            visibleCount={visibleItems.length}
                            onChange={setFilters}
                        />
                    )}

                    {isPending && visibleWaitingItems.length > 0 && (
                        <BulkActions
                            batchId={batch.id}
                            selectedItems={selectedItems}
                            waitingItems={visibleWaitingItems}
                            productOptions={productOptions}
                            decisions={decisions}
                            onSelect={(ids) => setSelection(new Set(ids))}
                            onApply={(itemIds) =>
                                setConfirming({
                                    action: 'apply-selected',
                                    itemIds,
                                })
                            }
                        />
                    )}

                    {visibleItems.length === 0 && (
                        <div className="flex flex-col items-center gap-2 rounded-xl border border-dashed p-8 text-center text-sm text-muted-foreground">
                            No items match these filters.
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setFilters(NO_FILTERS)}
                            >
                                Clear filters
                            </Button>
                        </div>
                    )}

                    <div className="grid gap-4 md:grid-cols-2 2xl:grid-cols-3">
                        {visibleItems.map((item) => {
                            const isReviewable =
                                isPending && item.status === 'pending';
                            const isSelected = selection.has(item.id);

                            return (
                                <article
                                    key={item.id}
                                    className={cn(
                                        'flex min-w-0 flex-col gap-4 rounded-xl border bg-card p-4 text-card-foreground shadow-sm transition-[border-color,box-shadow]',
                                        isReviewable &&
                                            isSelected &&
                                            'border-primary ring-2 ring-primary/20',
                                    )}
                                >
                                    <div className="flex items-start gap-3">
                                        {isReviewable && (
                                            <Checkbox
                                                className="mt-0.5"
                                                checked={isSelected}
                                                onCheckedChange={() =>
                                                    toggle(item.id)
                                                }
                                                aria-label={`Select ${item.payload.name}`}
                                            />
                                        )}
                                        <div className="flex flex-1 flex-wrap items-center gap-1.5">
                                            <Badge
                                                variant={
                                                    ITEM_KIND_VARIANTS[
                                                        item.kind
                                                    ]
                                                }
                                            >
                                                {item.kind_label}
                                            </Badge>
                                            {item.is_sold_out && (
                                                <Badge variant="danger">
                                                    Sold out
                                                </Badge>
                                            )}
                                        </div>
                                        <StatusBadge item={item} />
                                    </div>

                                    <SupplierSummary item={item} />

                                    {isReviewable && (
                                        <QuoteSummary quote={item.quote} />
                                    )}

                                    {item.kind === 'new' && (
                                        <ProposedListing
                                            payload={item.payload}
                                        />
                                    )}

                                    {item.error && (
                                        <Alert variant="destructive">
                                            <AlertDescription>
                                                {item.error}
                                            </AlertDescription>
                                        </Alert>
                                    )}

                                    {isReviewable && (
                                        <div className="mt-auto border-t pt-4">
                                            <DecisionForm
                                                key={`${item.decision}-${item.target_variant_id}-${item.target_product_id}-${item.manual_npr_per_credit}`}
                                                batchId={batch.id}
                                                item={item}
                                                variantOptions={variantOptions}
                                                productOptions={productOptions}
                                                decisions={decisions}
                                                applying={
                                                    applyingItemId === item.id
                                                }
                                                onApply={() => {
                                                    setApplyingItemId(item.id);
                                                    apply([item.id], () =>
                                                        setApplyingItemId(null),
                                                    );
                                                }}
                                            />
                                        </div>
                                    )}
                                </article>
                            );
                        })}
                    </div>
                </div>
            </PagePanel>

            {confirming?.action === 'apply-all' && (
                <ConfirmDialog
                    title={`Apply ${decidedCount} decided ${decidedCount === 1 ? 'item' : 'items'}?`}
                    description="Offers are updated, new products are created hidden, and supplier choices are re-run. Undecided items stay waiting."
                    confirmLabel="Apply"
                    onOpenChange={(open) => !open && setConfirming(null)}
                    onConfirm={() =>
                        apply(undefined, () => setConfirming(null))
                    }
                />
            )}

            {confirming?.action === 'apply-selected' && (
                <ConfirmDialog
                    title={`Apply ${confirming.itemIds.length} selected ${confirming.itemIds.length === 1 ? 'item' : 'items'}?`}
                    description="Offers are updated, new products are created hidden, and supplier choices are re-run. Other items stay waiting."
                    confirmLabel="Apply"
                    onOpenChange={(open) => !open && setConfirming(null)}
                    onConfirm={() =>
                        apply(confirming.itemIds, () => setConfirming(null))
                    }
                />
            )}

            {confirming?.action === 'reject' && (
                <ConfirmDialog
                    title="Reject this batch?"
                    description="Nothing in the catalog changes. Items will be raised again by the next scan."
                    confirmLabel="Reject"
                    onOpenChange={(open) => !open && setConfirming(null)}
                    onConfirm={() =>
                        router.post(
                            rejectBatch.url(batch.id),
                            {},
                            { onFinish: () => setConfirming(null) },
                        )
                    }
                />
            )}
        </>
    );
}
