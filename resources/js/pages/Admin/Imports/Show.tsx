import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    apply as applyBatch,
    reject as rejectBatch,
    updateItem,
} from '@/actions/App/Http/Controllers/Admin/ImportBatchController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { PagePanel } from '@/components/page-panel';
import { SeoHead } from '@/components/seo-head';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatNpr } from '@/lib/currency';
import { formatCredits } from '@/lib/wallet-credits';

type Option = { id: number; label: string };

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
    productOptions: Option[];
    decisions: { value: string; label: string }[];
};

const STATUS_LABELS: Record<Item['status'], string> = {
    pending: 'Waiting',
    applied: 'Applied',
    skipped: 'Skipped',
};

const NEW_DECISIONS = ['link', 'new_variant', 'new_product', 'skip'];
const CHANGE_DECISIONS = ['apply', 'skip'];

/** What the supplier lists now, with the old value where it changed. */
function SupplierColumn({ item }: { item: Item }) {
    const { payload } = item;
    const previous = payload.previous ?? {};

    return (
        <div className="grid gap-1">
            <div className="font-medium">{payload.name}</div>
            {previous.name && previous.name !== payload.name && (
                <div className="text-xs text-muted-foreground line-through">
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
            {item.kind === 'new' && payload.product && (
                <details className="text-xs">
                    <summary className="cursor-pointer text-muted-foreground">
                        Proposed listing
                    </summary>
                    <div className="mt-2 grid gap-1">
                        <div>
                            <b>{payload.product.title}</b> ·{' '}
                            {payload.variant?.name}
                        </div>
                        {payload.product.description && (
                            <p>{payload.product.description}</p>
                        )}
                        {payload.variant?.details && (
                            <p>{payload.variant.details}</p>
                        )}
                        {payload.variant?.validity_months && (
                            <p>
                                Validity: {payload.variant.validity_months} mo.
                            </p>
                        )}
                        {!!payload.product.category_slugs?.length && (
                            <p>
                                Categories:{' '}
                                {payload.product.category_slugs.join(', ')}
                            </p>
                        )}
                        {payload.product.seo_title && (
                            <p>SEO title: {payload.product.seo_title}</p>
                        )}
                        {payload.product.seo_description && (
                            <p>
                                Meta description:{' '}
                                {payload.product.seo_description}
                            </p>
                        )}
                        {payload.variant?.hidden_description && (
                            <p className="whitespace-pre-line text-muted-foreground">
                                Members only:{' '}
                                {payload.variant.hidden_description}
                            </p>
                        )}
                        {payload.guide && (
                            <p className="text-muted-foreground">
                                Draft guide: {payload.guide.title}
                            </p>
                        )}
                    </div>
                </details>
            )}
        </div>
    );
}

function DecisionForm({
    batchId,
    item,
    variantOptions,
    productOptions,
    decisions,
}: {
    batchId: number;
    item: Item;
    variantOptions: Option[];
    productOptions: Option[];
    decisions: Props['decisions'];
}) {
    const form = useForm({
        decision: item.decision ?? '',
        target_variant_id: item.target_variant_id?.toString() ?? '',
        target_product_id: item.target_product_id?.toString() ?? '',
        manual_npr_per_credit: item.manual_npr_per_credit ?? '',
    });

    const allowed = item.kind === 'new' ? NEW_DECISIONS : CHANGE_DECISIONS;
    const isSaved = item.decision !== null;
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
                <SelectTrigger aria-label={`Decision for ${item.payload.name}`}>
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
                    <SelectTrigger aria-label="Variant to link to">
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
                <Select
                    value={form.data.target_product_id}
                    onValueChange={(value) =>
                        form.setData('target_product_id', String(value))
                    }
                >
                    <SelectTrigger aria-label="Product to add the variant to">
                        <SelectValue placeholder="Choose a product" />
                    </SelectTrigger>
                    <SelectContent>
                        {productOptions.map((option) => (
                            <SelectItem
                                key={option.id}
                                value={String(option.id)}
                            >
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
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
                {isSaved && !form.isDirty ? 'Decision saved' : 'Save decision'}
            </Button>
        </form>
    );
}

export default function ImportShow({
    batch,
    items,
    variantOptions,
    productOptions,
    decisions,
}: Props) {
    const [confirming, setConfirming] = useState<'apply' | 'reject' | null>(
        null,
    );
    const isPending = batch.status === 'pending';
    const decidedCount = items.filter(
        (item) => item.status === 'pending' && item.decision !== null,
    ).length;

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
                                onClick={() => setConfirming('reject')}
                            >
                                Reject
                            </Button>
                            <Button
                                disabled={decidedCount === 0}
                                onClick={() => setConfirming('apply')}
                            >
                                Apply {decidedCount} decided
                            </Button>
                        </div>
                    )
                }
            >
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Kind</TableHead>
                            <TableHead>Supplier lists</TableHead>
                            <TableHead>Would sell at</TableHead>
                            <TableHead className="w-72">Decision</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {items.map((item) => (
                            <TableRow key={item.id} className="align-top">
                                <TableCell>
                                    <Badge variant="outline">
                                        {item.kind_label}
                                    </Badge>
                                </TableCell>
                                <TableCell>
                                    <SupplierColumn item={item} />
                                    {item.error && (
                                        <Alert
                                            variant="destructive"
                                            className="mt-2"
                                        >
                                            <AlertDescription>
                                                {item.error}
                                            </AlertDescription>
                                        </Alert>
                                    )}
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {item.quote ? (
                                        item.quote.selling_price_npr !==
                                        null ? (
                                            <div className="grid gap-1">
                                                <span>
                                                    {formatNpr(
                                                        item.quote
                                                            .selling_price_npr,
                                                    )}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    Cost{' '}
                                                    {formatNpr(
                                                        item.quote
                                                            .total_cost_npr ??
                                                            0,
                                                    )}
                                                </span>
                                            </div>
                                        ) : (
                                            <span className="text-sm text-destructive">
                                                {item.quote.warning}
                                            </span>
                                        )
                                    ) : (
                                        <span className="text-muted-foreground">
                                            —
                                        </span>
                                    )}
                                </TableCell>
                                <TableCell>
                                    {isPending && item.status === 'pending' ? (
                                        <DecisionForm
                                            batchId={batch.id}
                                            item={item}
                                            variantOptions={variantOptions}
                                            productOptions={productOptions}
                                            decisions={decisions}
                                        />
                                    ) : (
                                        <Badge
                                            variant={
                                                item.status === 'applied'
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                        >
                                            {STATUS_LABELS[item.status]}
                                        </Badge>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </PagePanel>

            {confirming === 'apply' && (
                <ConfirmDialog
                    title={`Apply ${decidedCount} decided items?`}
                    description="Offers are updated, new products are created hidden, and supplier choices are re-run. Undecided items stay waiting."
                    confirmLabel="Apply"
                    onOpenChange={(open) => !open && setConfirming(null)}
                    onConfirm={() =>
                        router.post(
                            applyBatch.url(batch.id),
                            {},
                            {
                                preserveScroll: true,
                                onFinish: () => setConfirming(null),
                            },
                        )
                    }
                />
            )}

            {confirming === 'reject' && (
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
