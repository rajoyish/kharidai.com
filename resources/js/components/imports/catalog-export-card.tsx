import { useForm, usePoll } from '@inertiajs/react';
import { AlertTriangle, Download } from 'lucide-react';
import { useEffect } from 'react';
import {
    download as downloadExport,
    store as storeExport,
} from '@/actions/App/Http/Controllers/Admin/SupplierCatalogExportController';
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
import { SHOP_TIME_ZONE } from '@/lib/dates';

export type ExportSupplier = {
    id: number;
    name: string;
    /** Has a bot username and a scan recipe. */
    is_scannable: boolean;
};

export type CatalogExport = {
    id: number;
    supplier_id: number;
    supplier_name: string;
    status: 'pending' | 'running' | 'ready' | 'failed';
    status_label: string;
    error: string | null;
    requester_name: string | null;
    requested_at: string | null;
    started_at: string | null;
    /** The scheduler tick that picks a queued export up. */
    starts_at: string | null;
    /** How long this supplier's last successful export took. */
    expected_seconds: number | null;
    /** The last successful scan: still downloadable while a newer export runs or after it fails. */
    file: {
        items_count: number;
        in_stock_count: number;
        /** Items the bot listed without a price, left out of the file. */
        unpriced_count: number;
        full_catalog: boolean;
        read_at: string | null;
        /** The name the file downloads as, quoted by the setup prompt. */
        download_name: string;
    } | null;
};

const statusVariant = {
    pending: 'info',
    running: 'info',
    ready: 'success',
    failed: 'danger',
} as const;

const timestamp = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: SHOP_TIME_ZONE,
});

/**
 * Step 1: read a supplier's bot and download its catalog as an import file
 * with TODOs for the local agent. The scan runs at the next scheduler tick,
 * so the list polls while an export is queued or scanning.
 */
export function CatalogExportCard({
    suppliers,
    exports,
    scannerBlockedReason,
}: {
    suppliers: ExportSupplier[];
    exports: CatalogExport[];
    /** Why no supplier can be scanned right now, or null. */
    scannerBlockedReason: string | null;
}) {
    const form = useForm<{ supplier_id: string; partial: boolean }>({
        supplier_id: '',
        partial: false,
    });

    const isWaiting = exports.some(
        (entry) => entry.status === 'pending' || entry.status === 'running',
    );
    const { start, stop } = usePoll(
        10000,
        { only: ['exports', 'scannerBlockedReason'] },
        { autoStart: isWaiting },
    );

    // Nothing changes once every export has finished, so polling stops
    // rather than waking the server for nothing.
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
                <CardTitle>1. Export a supplier catalog</CardTitle>
                <CardDescription>
                    Reads the supplier&apos;s bot without changing anything and
                    gives you a JSON file to enrich. The scan runs within five
                    minutes, never alongside a scheduled one.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-5">
                {scannerBlockedReason && (
                    <Alert variant="destructive">
                        <AlertTriangle />
                        <AlertTitle>Exports cannot run</AlertTitle>
                        <AlertDescription>
                            {scannerBlockedReason}
                        </AlertDescription>
                    </Alert>
                )}
                <form
                    className="grid items-end gap-4 sm:grid-cols-[1fr_auto]"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(storeExport.url(), { preserveScroll: true });
                    }}
                >
                    <FormField
                        id="export_supplier_id"
                        label="Supplier"
                        error={form.errors.supplier_id}
                    >
                        <Select
                            value={form.data.supplier_id}
                            onValueChange={(value) =>
                                form.setData('supplier_id', String(value))
                            }
                        >
                            <SelectTrigger id="export_supplier_id">
                                <SelectValue placeholder="Choose a supplier" />
                            </SelectTrigger>
                            <SelectContent>
                                {suppliers.map((supplier) => (
                                    <SelectItem
                                        key={supplier.id}
                                        value={String(supplier.id)}
                                        disabled={!supplier.is_scannable}
                                    >
                                        {supplier.name}
                                        {!supplier.is_scannable &&
                                            ' (no bot or recipe)'}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </FormField>
                    <Button
                        type="submit"
                        disabled={
                            form.processing ||
                            !form.data.supplier_id ||
                            scannerBlockedReason !== null
                        }
                    >
                        Export
                    </Button>
                    <div className="flex items-start gap-2 sm:col-span-2">
                        <Checkbox
                            id="export_partial"
                            checked={form.data.partial}
                            onCheckedChange={(checked) =>
                                form.setData('partial', checked === true)
                            }
                        />
                        <Label
                            htmlFor="export_partial"
                            className="grid gap-0.5 font-normal"
                        >
                            Partial file
                            <span className="text-xs text-muted-foreground">
                                Tick when you will upload only some of the
                                items, so nothing left out is marked missing.
                            </span>
                        </Label>
                    </div>
                </form>

                {exports.length > 0 && (
                    <ul className="divide-y rounded-md border">
                        {exports.map((entry) => (
                            <li
                                key={entry.id}
                                className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
                            >
                                <div className="grid min-w-0 flex-1 gap-1">
                                    <div className="flex items-center gap-2">
                                        <span className="truncate font-medium">
                                            {entry.supplier_name}
                                        </span>
                                        <Badge
                                            variant={
                                                statusVariant[entry.status]
                                            }
                                        >
                                            {entry.status_label}
                                        </Badge>
                                    </div>
                                    <ExportSummary entry={entry} />
                                    {(entry.status === 'pending' ||
                                        entry.status === 'running') && (
                                        <TaskProgress
                                            className="mt-1 max-w-md"
                                            waitingFor="the scanner"
                                            task={{
                                                status: entry.status,
                                                requested_at:
                                                    entry.requested_at,
                                                starts_at: entry.starts_at,
                                                started_at: entry.started_at,
                                                expected_seconds:
                                                    entry.expected_seconds,
                                            }}
                                        />
                                    )}
                                </div>
                                {entry.file && (
                                    <Button asChild variant="outline" size="sm">
                                        <a
                                            href={downloadExport.url(entry.id)}
                                            download
                                        >
                                            <Download />
                                            {entry.status === 'ready'
                                                ? 'Download JSON'
                                                : 'Download last file'}
                                        </a>
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function ExportSummary({ entry }: { entry: CatalogExport }) {
    return (
        <>
            {entry.status === 'pending' && entry.requested_at && (
                <p className="text-xs text-muted-foreground">
                    Requested {timestamp.format(new Date(entry.requested_at))}
                    {entry.requester_name && ` by ${entry.requester_name}`}
                </p>
            )}
            {entry.status === 'running' && entry.started_at && (
                <p className="text-xs text-muted-foreground">
                    Scanning since{' '}
                    {timestamp.format(new Date(entry.started_at))}
                </p>
            )}
            {entry.status === 'failed' && (
                <p className="text-sm text-destructive">{entry.error}</p>
            )}
            {entry.file && (
                <p className="text-xs text-muted-foreground tabular-nums">
                    {entry.status === 'ready' ? '' : 'Last file: '}
                    {entry.file.items_count} priced{' '}
                    {entry.file.items_count === 1 ? 'item' : 'items'},{' '}
                    {entry.file.in_stock_count} in stock
                    {entry.file.unpriced_count > 0 &&
                        `, ${entry.file.unpriced_count} without a price left out`}
                    {' · '}
                    {entry.file.full_catalog ? 'full catalog' : 'partial'}
                    {entry.file.read_at &&
                        ` · read ${timestamp.format(new Date(entry.file.read_at))}`}
                </p>
            )}
        </>
    );
}
