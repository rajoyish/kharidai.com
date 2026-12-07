import { Link, useForm } from '@inertiajs/react';
import {
    show as showImport,
    store as storeImport,
} from '@/actions/App/Http/Controllers/Admin/ImportBatchController';
import { PagePanel } from '@/components/page-panel';
import { PaginationLinks } from '@/components/pagination-links';
import type { PaginationLink } from '@/components/pagination-links';
import { FormField } from '@/components/procurement/form-field';
import { SeoHead } from '@/components/seo-head';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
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
import { SHOP_TIME_ZONE } from '@/lib/dates';

type BatchRow = {
    id: number;
    supplier_name: string;
    source_label: string;
    status: 'pending' | 'applied' | 'rejected';
    status_label: string;
    items_count: number;
    pending_items_count: number;
    creator_name: string | null;
    created_at: string;
};

const createdAt = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: SHOP_TIME_ZONE,
});

export default function ImportsIndex({
    batches,
    suppliers,
}: {
    batches: { data: BatchRow[]; links: PaginationLink[] };
    suppliers: { id: number; name: string }[];
}) {
    const upload = useForm<{
        supplier_id: string;
        file: File | null;
        include_ignored: boolean;
    }>({
        supplier_id: '',
        file: null,
        include_ignored: false,
    });

    return (
        <>
            <SeoHead title="Imports" />

            <PagePanel
                eyebrow="Catalog"
                title="Imports"
                description="Supplier catalogs waiting for review. Nothing reaches the store until you approve it."
                variant="transparent"
            >
                <div className="flex flex-col gap-6">
                    <Card>
                        <CardHeader>
                            <CardTitle>Upload a catalog file</CardTitle>
                            <CardDescription>
                                A JSON file in import schema version 1, usually
                                written by a local agent with{' '}
                                <code>php artisan suppliers:export-batch</code>.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form
                                className="grid items-end gap-4 sm:grid-cols-[1fr_1fr_auto]"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    upload.post(storeImport.url(), {
                                        forceFormData: true,
                                    });
                                }}
                            >
                                <FormField
                                    id="import_supplier_id"
                                    label="Supplier"
                                    error={upload.errors.supplier_id}
                                >
                                    <Select
                                        value={upload.data.supplier_id}
                                        onValueChange={(value) =>
                                            upload.setData(
                                                'supplier_id',
                                                String(value),
                                            )
                                        }
                                    >
                                        <SelectTrigger id="import_supplier_id">
                                            <SelectValue placeholder="Choose a supplier" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {suppliers.map((supplier) => (
                                                <SelectItem
                                                    key={supplier.id}
                                                    value={String(supplier.id)}
                                                >
                                                    {supplier.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </FormField>
                                <FormField
                                    id="import_file"
                                    label="JSON file"
                                    error={upload.errors.file}
                                >
                                    <Input
                                        id="import_file"
                                        type="file"
                                        accept="application/json,.json"
                                        onChange={(event) =>
                                            upload.setData(
                                                'file',
                                                event.target.files?.[0] ?? null,
                                            )
                                        }
                                    />
                                </FormField>
                                <Button
                                    type="submit"
                                    disabled={upload.processing}
                                >
                                    Upload
                                </Button>
                                <div className="flex items-start gap-2 sm:col-span-3">
                                    <Checkbox
                                        id="import_include_ignored"
                                        checked={upload.data.include_ignored}
                                        onCheckedChange={(checked) =>
                                            upload.setData(
                                                'include_ignored',
                                                checked === true,
                                            )
                                        }
                                    />
                                    <Label
                                        htmlFor="import_include_ignored"
                                        className="grid gap-0.5 font-normal"
                                    >
                                        Include items skipped before
                                        <span className="text-xs text-muted-foreground">
                                            Items you skipped in an earlier
                                            batch are left out unless this is
                                            ticked.
                                        </span>
                                    </Label>
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Batch</TableHead>
                                <TableHead>Supplier</TableHead>
                                <TableHead>From</TableHead>
                                <TableHead>Items</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Created</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {batches.data.length === 0 ? (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="text-center text-muted-foreground"
                                    >
                                        No batches yet.
                                    </TableCell>
                                </TableRow>
                            ) : (
                                batches.data.map((batch) => (
                                    <TableRow key={batch.id}>
                                        <TableCell>
                                            <Link
                                                href={showImport.url(batch.id)}
                                                className="font-medium underline-offset-4 hover:underline"
                                            >
                                                #{batch.id}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            {batch.supplier_name}
                                        </TableCell>
                                        <TableCell>
                                            {batch.source_label}
                                            {batch.creator_name &&
                                                ` · ${batch.creator_name}`}
                                        </TableCell>
                                        <TableCell className="tabular-nums">
                                            {batch.pending_items_count} of{' '}
                                            {batch.items_count} waiting
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={
                                                    batch.status === 'pending'
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                            >
                                                {batch.status_label}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            {createdAt.format(
                                                new Date(batch.created_at),
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                    <PaginationLinks
                        links={batches.links}
                        label="Import batch pages"
                    />
                </div>
            </PagePanel>
        </>
    );
}
