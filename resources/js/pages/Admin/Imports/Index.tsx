import { Link, router } from '@inertiajs/react';
import { Download, Trash2 } from 'lucide-react';
import { useState } from 'react';
import {
    categories as categoriesDownload,
    destroy as destroyImport,
    download as downloadImport,
    show as showImport,
} from '@/actions/App/Http/Controllers/Admin/ImportBatchController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { AiEnrichCard } from '@/components/imports/ai-enrich-card';
import type {
    AiEnrichmentStatus,
    CatalogEnrichment,
} from '@/components/imports/ai-enrich-card';
import { CatalogExportCard } from '@/components/imports/catalog-export-card';
import type {
    CatalogExport,
    ExportSupplier,
} from '@/components/imports/catalog-export-card';
import { CheckUploadCard } from '@/components/imports/check-upload-card';
import { EnrichLocallyCard } from '@/components/imports/enrich-locally-card';
import type { CategoryReference } from '@/components/imports/enrich-locally-card';
import { PagePanel } from '@/components/page-panel';
import { PaginationLinks } from '@/components/pagination-links';
import type { PaginationLink } from '@/components/pagination-links';
import { SeoHead } from '@/components/seo-head';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatShopDayTime } from '@/lib/dates';

type BatchRow = {
    id: number;
    supplier_name: string;
    source_label: string;
    status: 'pending' | 'applied' | 'rejected';
    status_label: string;
    items_count: number;
    pending_items_count: number;
    can_download: boolean;
    creator_name: string | null;
    created_at: string;
};

const BATCH_STATUS_VARIANTS = {
    pending: 'warning',
    applied: 'success',
    rejected: 'danger',
} as const;

export default function ImportsIndex({
    batches,
    suppliers,
    exports,
    enrichments,
    aiEnrichment,
    categories,
    scannerBlockedReason,
}: {
    batches: { data: BatchRow[]; links: PaginationLink[] };
    suppliers: ExportSupplier[];
    scannerBlockedReason: string | null;
    exports: CatalogExport[];
    enrichments: CatalogEnrichment[];
    aiEnrichment: AiEnrichmentStatus;
    categories: CategoryReference[];
}) {
    const [batchToDelete, setBatchToDelete] = useState<BatchRow | null>(null);

    return (
        <>
            <SeoHead title="Imports" />

            <PagePanel
                eyebrow="Catalog"
                title="Imports"
                description="Export a supplier catalog, enrich it with AI or locally, check and upload it, then review. Nothing reaches the store until you approve it."
                variant="transparent"
            >
                <div className="flex flex-col gap-6">
                    <CatalogExportCard
                        suppliers={suppliers}
                        exports={exports}
                        scannerBlockedReason={scannerBlockedReason}
                    />
                    <AiEnrichCard
                        exports={exports}
                        enrichments={enrichments}
                        status={aiEnrichment}
                    />
                    <EnrichLocallyCard
                        categories={categories}
                        exports={exports}
                    />

                    <CheckUploadCard suppliers={suppliers} />

                    <div className="flex flex-col gap-1">
                        <h2 className="text-lg font-semibold">
                            4. Review batches
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            Rejected batches are deleted automatically after 7
                            days and applied ones after 30. Batches waiting for
                            review are kept until you approve or reject them. To
                            enrich a waiting batch locally without scanning the
                            bot again, download its JSON and categories.json and
                            follow step 2's local route; uploading the result in
                            step 3 updates the waiting items.
                        </p>
                    </div>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Batch</TableHead>
                                <TableHead>Supplier</TableHead>
                                <TableHead>From</TableHead>
                                <TableHead>Items</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>Created</TableHead>
                                <TableHead>
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {batches.data.length === 0 ? (
                                <TableRow>
                                    <TableCell
                                        colSpan={7}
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
                                                    BATCH_STATUS_VARIANTS[
                                                        batch.status
                                                    ]
                                                }
                                            >
                                                {batch.status_label}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            {formatShopDayTime(
                                                new Date(batch.created_at),
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap">
                                            {batch.can_download && (
                                                <div className="inline-flex gap-1">
                                                    <Button
                                                        asChild
                                                        variant="ghost"
                                                        size="sm"
                                                    >
                                                        <a
                                                            href={downloadImport.url(
                                                                batch.id,
                                                            )}
                                                            download
                                                            aria-label={`Download the new items of batch #${batch.id} as JSON, to enrich locally`}
                                                        >
                                                            <Download />
                                                            JSON
                                                        </a>
                                                    </Button>
                                                    <Button
                                                        asChild
                                                        variant="ghost"
                                                        size="sm"
                                                    >
                                                        <a
                                                            href={categoriesDownload.url()}
                                                            download
                                                            aria-label="Download categories.json"
                                                        >
                                                            <Download />
                                                            Categories
                                                        </a>
                                                    </Button>
                                                </div>
                                            )}
                                            {batch.status !== 'pending' && (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    aria-label={`Delete batch #${batch.id}`}
                                                    onClick={() =>
                                                        setBatchToDelete(batch)
                                                    }
                                                >
                                                    <Trash2 />
                                                </Button>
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
                        only={['batches']}
                    />
                </div>
            </PagePanel>

            {batchToDelete && (
                <ConfirmDialog
                    title={`Delete batch #${batchToDelete.id}?`}
                    description={`The ${batchToDelete.status_label.toLowerCase()} batch from ${batchToDelete.supplier_name} and its ${batchToDelete.items_count} items are removed for good. The catalog does not change: approved products stay, and skipped items stay skipped.`}
                    confirmLabel="Delete batch"
                    onOpenChange={(open) => !open && setBatchToDelete(null)}
                    onConfirm={() =>
                        router.delete(destroyImport.url(batchToDelete.id), {
                            preserveScroll: true,
                            onFinish: () => setBatchToDelete(null),
                        })
                    }
                />
            )}
        </>
    );
}
