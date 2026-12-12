import { Link, router, useForm, usePoll } from '@inertiajs/react';
import {
    AlertTriangle,
    CircleAlert,
    Download,
    ListChecks,
    Sparkles,
    Trash2,
    X,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    createBatch,
    destroy as destroyEnrichment,
    dismiss as dismissEnrichment,
    download as downloadEnrichment,
    reviewWaiting,
    store as storeEnrichment,
} from '@/actions/App/Http/Controllers/Admin/CatalogEnrichmentController';
import { show as showImport } from '@/actions/App/Http/Controllers/Admin/ImportBatchController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import type { CatalogExport } from '@/components/imports/catalog-export-card';
import { CheckResult } from '@/components/imports/check-upload-card';
import type { CheckReport } from '@/components/imports/check-upload-card';
import { FormField } from '@/components/procurement/form-field';
import { TaskProgress } from '@/components/task-progress';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatShopDayTime } from '@/lib/dates';

type Decision =
    'linked' | 'ignored' | 'sold_out' | 'link' | 'new_variant' | 'new_product';

export type CatalogEnrichment = {
    id: number;
    supplier_id: number;
    supplier_name: string;
    /** What started the run: an admin, an export, or a scan's new items. */
    trigger_label: string;
    /** The review batch the run's file went into, if it made one. */
    import_batch_id: number | null;
    status: 'pending' | 'running' | 'ready' | 'failed';
    status_label: string;
    error: string | null;
    model: string | null;
    requester_name: string | null;
    requested_at: string | null;
    started_at: string | null;
    /** The scheduler tick that picks a queued run up. */
    starts_at: string | null;
    /** How long this supplier's last finished run took. */
    expected_seconds: number | null;
    items_total: number;
    items_done: number;
    usage: { requests: number; input_tokens: number; output_tokens: number };
    /** The last finished run: kept while a newer one runs or after it fails. */
    file: {
        items_count: number;
        check: CheckReport | null;
        review_plan: {
            key: string;
            name: string;
            decision: Decision;
            target: string | null;
            target_id: number | null;
            note: string | null;
        }[];
        finished_at: string | null;
        /** The export was scanned again after this file was written. */
        is_outdated: boolean;
        download_name: string;
    } | null;
};

export type AiEnrichmentStatus = {
    /** Why AI enrichment cannot run, or null when it can. */
    blocked_reason: string | null;
    model: string;
};

const statusVariant = {
    pending: 'info',
    running: 'info',
    ready: 'success',
    failed: 'danger',
} as const;

const decisionLabel: Record<Decision, string> = {
    link: 'Link',
    new_variant: 'New variant',
    new_product: 'New product',
    linked: 'Already linked',
    sold_out: 'Sold out',
    ignored: 'Skipped before',
};

/** Decisions the admin acts on in review; the rest are only counted. */
const ACTIONABLE: Decision[] = ['link', 'new_variant', 'new_product'];

/**
 * Step 2, on the server: the AI enriches the supplier's export with the same
 * rules the local agent follows, and the result goes through the upload check.
 * It runs on its own after every export and whenever a scan leaves new items
 * waiting, and puts its file into a review batch with decisions filled in.
 * Runs start at the next scheduler tick, so the list polls while one is
 * queued or running. The local route below stays available whatever happens
 * here.
 */
export function AiEnrichCard({
    exports,
    enrichments,
    status,
}: {
    exports: CatalogExport[];
    enrichments: CatalogEnrichment[];
    status: AiEnrichmentStatus;
}) {
    const withFile = exports.filter((entry) => entry.file !== null);
    const form = useForm<{ supplier_id: string }>({ supplier_id: '' });
    const [isQueueingReview, setQueueingReview] = useState(false);

    const isWaiting = enrichments.some(
        (entry) => entry.status === 'pending' || entry.status === 'running',
    );
    const { start, stop } = usePoll(
        5000,
        { only: ['enrichments'] },
        { autoStart: isWaiting },
    );

    useEffect(() => {
        if (isWaiting) {
            start();
        } else {
            stop();
        }
    }, [isWaiting, start, stop]);

    return (
        <Card>
            <CardHeader>
                <CardTitle>2. Enrich it with AI</CardTitle>
                <CardDescription>
                    Runs on its own after every export and whenever a scan finds
                    new items. The server reads the live catalog and writes
                    titles, descriptions, SEO copy, variant names, members-only
                    terms and guides with {status.model}, under the same rules
                    as the local agent. Every <code>key</code>,{' '}
                    <code>name</code>, <code>cost_credits</code> and{' '}
                    <code>in_stock</code> stays as exported, and the result is
                    checked against every upload rule. A file that passes goes
                    into a review batch with each new item&apos;s decision
                    (link, new variant or new product) filled in for you to
                    check. Nothing is created until you approve, and new
                    products stay hidden until you publish them. If AI is
                    unavailable, enrich it locally instead.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-5">
                {status.blocked_reason ? (
                    <Alert>
                        <AlertTriangle className="text-warning" />
                        <AlertTitle>AI enrichment is unavailable</AlertTitle>
                        <AlertDescription>
                            {status.blocked_reason}
                        </AlertDescription>
                    </Alert>
                ) : (
                    <form
                        className="grid items-end gap-4 sm:grid-cols-[1fr_auto]"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(storeEnrichment.url(), {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <FormField
                            id="enrich_supplier_id"
                            label="Export to enrich"
                            error={form.errors.supplier_id}
                            hint={
                                withFile.length === 0
                                    ? 'Export a supplier catalog in step 1 first.'
                                    : undefined
                            }
                        >
                            <Select
                                value={form.data.supplier_id}
                                onValueChange={(value) =>
                                    form.setData('supplier_id', String(value))
                                }
                            >
                                <SelectTrigger id="enrich_supplier_id">
                                    <SelectValue placeholder="Choose an export" />
                                </SelectTrigger>
                                <SelectContent>
                                    {withFile.map((entry) => (
                                        <SelectItem
                                            key={entry.id}
                                            value={String(entry.supplier_id)}
                                        >
                                            {entry.supplier_name} (
                                            {entry.file?.items_count} items)
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </FormField>
                        <Button
                            type="submit"
                            className="w-fit"
                            disabled={form.processing || !form.data.supplier_id}
                        >
                            <Sparkles />
                            Enrich with AI
                        </Button>
                    </form>
                )}

                {!status.blocked_reason && (
                    <div className="flex flex-col items-start gap-2 sm:flex-row sm:items-center sm:gap-3">
                        <Button
                            type="button"
                            variant="outline"
                            disabled={isQueueingReview}
                            onClick={() =>
                                router.post(
                                    reviewWaiting.url(),
                                    {},
                                    {
                                        preserveScroll: true,
                                        onStart: () => setQueueingReview(true),
                                        onFinish: () =>
                                            setQueueingReview(false),
                                    },
                                )
                            }
                        >
                            <ListChecks />
                            Review waiting batches with AI
                        </Button>
                        <p className="text-sm text-muted-foreground">
                            Proposes a decision for every new item in the
                            batches below that has none yet.
                        </p>
                    </div>
                )}

                {enrichments.length > 0 && (
                    <ul className="divide-y overflow-hidden rounded-lg border">
                        {enrichments.map((entry) => (
                            <EnrichmentRow key={entry.id} entry={entry} />
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function EnrichmentRow({ entry }: { entry: CatalogEnrichment }) {
    const batch = useForm<{ include_ignored: boolean }>({
        include_ignored: false,
    });
    // The server reports a file it refuses under `enrichment`, a key the
    // form itself does not send.
    const batchError = (batch.errors as Partial<Record<string, string>>)
        .enrichment;
    const [isPlanOpen, setPlanOpen] = useState(false);
    const [isDismissing, setDismissing] = useState(false);
    const [isConfirmingDelete, setConfirmingDelete] = useState(false);
    const isInFlight = entry.status === 'pending' || entry.status === 'running';
    const file = entry.file;
    const actionable =
        file?.review_plan.filter((line) =>
            ACTIONABLE.includes(line.decision),
        ) ?? [];

    return (
        <li className="grid min-w-0 gap-3 p-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="grid min-w-0 flex-1 gap-1.5">
                    <div className="flex min-w-0 items-center gap-2">
                        <span className="truncate font-semibold">
                            {entry.supplier_name}
                        </span>
                        <Badge
                            variant={statusVariant[entry.status]}
                            className="shrink-0"
                        >
                            {entry.status_label}
                        </Badge>
                    </div>
                    <EnrichmentSummary entry={entry} />
                    {isInFlight && (
                        <TaskProgress
                            className="mt-1 max-w-md"
                            waitingFor="the scheduler"
                            task={{
                                status: entry.status as 'pending' | 'running',
                                requested_at: entry.requested_at,
                                starts_at: entry.starts_at,
                                started_at: entry.started_at,
                                expected_seconds: entry.expected_seconds,
                                stage_label:
                                    entry.status === 'running'
                                        ? `${entry.items_done} of ${entry.items_total} items written`
                                        : null,
                                stage_percent:
                                    entry.status === 'running' &&
                                    entry.items_total > 0
                                        ? Math.round(
                                              (entry.items_done /
                                                  entry.items_total) *
                                                  90,
                                          )
                                        : null,
                            }}
                        />
                    )}
                </div>
                {(file || !isInFlight) && (
                    <div className="flex flex-col items-start gap-2 sm:shrink-0 sm:flex-row">
                        {file && (
                            <Button asChild variant="outline" size="sm">
                                <a
                                    href={downloadEnrichment.url(entry.id)}
                                    download
                                >
                                    <Download />
                                    {entry.status === 'ready'
                                        ? 'Download JSON'
                                        : 'Download last file'}
                                </a>
                            </Button>
                        )}
                        {entry.status === 'ready' && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                aria-label={`Delete ${entry.supplier_name}'s AI enrichment run`}
                                onClick={() => setConfirmingDelete(true)}
                            >
                                <Trash2 />
                                Delete
                            </Button>
                        )}
                        {entry.status === 'failed' && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={isDismissing}
                                onClick={() =>
                                    router.post(
                                        dismissEnrichment.url(entry.id),
                                        {},
                                        {
                                            preserveScroll: true,
                                            onStart: () => setDismissing(true),
                                            onFinish: () =>
                                                setDismissing(false),
                                        },
                                    )
                                }
                            >
                                <X />
                                Dismiss
                            </Button>
                        )}
                    </div>
                )}
            </div>

            {file && (
                <>
                    {file.is_outdated && (
                        <Alert>
                            <AlertTriangle className="text-warning" />
                            <AlertDescription>
                                The export was scanned again after this file was
                                written. Enrich it again to use the newer scan.
                            </AlertDescription>
                        </Alert>
                    )}

                    {file.check && (
                        <CheckResult
                            report={file.check}
                            fileName={file.download_name}
                        />
                    )}

                    {file.review_plan.length > 0 && (
                        <div className="grid gap-2">
                            <button
                                type="button"
                                className="justify-self-start text-sm font-medium underline-offset-4 hover:underline"
                                aria-expanded={isPlanOpen}
                                onClick={() => setPlanOpen(!isPlanOpen)}
                            >
                                {isPlanOpen ? 'Hide' : 'Show'} review plan (
                                {actionable.length} to decide)
                            </button>
                            {isPlanOpen && <ReviewPlan file={file} />}
                        </div>
                    )}

                    {entry.import_batch_id !== null && (
                        <Button
                            asChild
                            size="sm"
                            className="justify-self-start"
                        >
                            <Link href={showImport.url(entry.import_batch_id)}>
                                Review batch #{entry.import_batch_id}
                            </Link>
                        </Button>
                    )}

                    {file.check?.passed && entry.import_batch_id === null && (
                        <form
                            className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:gap-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                batch.post(createBatch.url(entry.id));
                            }}
                        >
                            <Button
                                type="submit"
                                disabled={batch.processing || isInFlight}
                            >
                                Create batch for review
                            </Button>
                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id={`enrichment_${entry.id}_include_ignored`}
                                    checked={batch.data.include_ignored}
                                    onCheckedChange={(checked) =>
                                        batch.setData(
                                            'include_ignored',
                                            checked === true,
                                        )
                                    }
                                />
                                <Label
                                    htmlFor={`enrichment_${entry.id}_include_ignored`}
                                    className="font-normal"
                                >
                                    Include items skipped before
                                </Label>
                            </div>
                        </form>
                    )}
                    {batchError && (
                        <p className="text-sm text-destructive">{batchError}</p>
                    )}
                </>
            )}

            {isConfirmingDelete && (
                <ConfirmDialog
                    title={`Delete ${entry.supplier_name}'s AI enrichment run?`}
                    description={
                        entry.import_batch_id !== null
                            ? `The run and its enriched file are removed for good. Review batch #${entry.import_batch_id} stays in step 4, where you can still approve or reject it. The catalog does not change.`
                            : 'The run and its enriched file are removed for good. Download the JSON first if you still need it. The catalog does not change.'
                    }
                    confirmLabel="Delete run"
                    onOpenChange={(open) => !open && setConfirmingDelete(false)}
                    onConfirm={() =>
                        router.delete(destroyEnrichment.url(entry.id), {
                            preserveScroll: true,
                            onFinish: () => setConfirmingDelete(false),
                        })
                    }
                />
            )}
        </li>
    );
}

function EnrichmentSummary({ entry }: { entry: CatalogEnrichment }) {
    return (
        <>
            <p className="text-xs text-muted-foreground">
                {entry.trigger_label} · {entry.items_total}{' '}
                {entry.items_total === 1 ? 'item' : 'items'}
            </p>
            {entry.status === 'pending' && entry.requested_at && (
                <p className="text-xs text-muted-foreground">
                    Requested {formatShopDayTime(new Date(entry.requested_at))}
                    {entry.requester_name && ` by ${entry.requester_name}`}
                </p>
            )}
            {entry.status === 'failed' && entry.error && (
                <p className="mt-1 flex gap-2 rounded-md border border-destructive/20 bg-destructive/5 px-3 py-2 text-sm break-words text-destructive">
                    <CircleAlert
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden
                    />
                    <span className="min-w-0">{entry.error}</span>
                </p>
            )}
            {(entry.status === 'ready' || entry.status === 'failed') &&
                entry.usage.requests > 0 && (
                    <p className="text-xs text-muted-foreground tabular-nums">
                        {entry.model} · {entry.usage.requests}{' '}
                        {entry.usage.requests === 1 ? 'request' : 'requests'} ·{' '}
                        {entry.usage.input_tokens.toLocaleString()} in /{' '}
                        {entry.usage.output_tokens.toLocaleString()} out tokens
                        {entry.file?.finished_at &&
                            ` · written ${formatShopDayTime(new Date(entry.file.finished_at))}`}
                    </p>
                )}
        </>
    );
}

function ReviewPlan({
    file,
}: {
    file: NonNullable<CatalogEnrichment['file']>;
}) {
    const counted = file.review_plan.filter(
        (line) => !ACTIONABLE.includes(line.decision),
    );

    return (
        <div className="grid gap-2">
            <ul className="max-h-96 divide-y overflow-y-auto rounded-md border">
                {file.review_plan
                    .filter((line) => ACTIONABLE.includes(line.decision))
                    .map((line) => (
                        <li key={line.key} className="grid gap-0.5 px-4 py-2">
                            <p className="text-sm">
                                <span className="font-medium">{line.name}</span>
                                {' → '}
                                {decisionLabel[line.decision]}
                                {line.target && ` → ${line.target}`}
                            </p>
                            {line.note && (
                                <p className="text-xs text-muted-foreground">
                                    {line.note}
                                </p>
                            )}
                        </li>
                    ))}
            </ul>
            {counted.length > 0 && (
                <p className="text-xs text-muted-foreground">
                    Also{' '}
                    {Object.entries(
                        counted.reduce<Record<string, number>>((all, line) => {
                            all[line.decision] = (all[line.decision] ?? 0) + 1;

                            return all;
                        }, {}),
                    )
                        .map(
                            ([decision, count]) =>
                                `${count} ${decisionLabel[decision as Decision].toLowerCase()}`,
                        )
                        .join(', ')}
                    : no decision needed.
                </p>
            )}
        </div>
    );
}
