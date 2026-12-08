import { PagePanel } from '@/components/page-panel';
import { PaginationLinks } from '@/components/pagination-links';
import type { PaginationLink } from '@/components/pagination-links';
import { SeoHead } from '@/components/seo-head';
import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { SHOP_TIME_ZONE } from '@/lib/dates';

type AuditLog = {
    id: number;
    source_label: string;
    action: string;
    subject: string;
    user_name: string | null;
    before: Record<string, unknown> | null;
    after: Record<string, unknown> | null;
    recorded_at: string;
};

const recordedAt = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: SHOP_TIME_ZONE,
});

/** One "field: before → after" line per value that changed. */
function Changes({ log }: { log: AuditLog }) {
    const keys = Array.from(
        new Set([
            ...Object.keys(log.before ?? {}),
            ...Object.keys(log.after ?? {}),
        ]),
    );

    return (
        <ul className="grid gap-0.5 font-mono text-xs">
            {keys.map((key) => (
                <li key={key}>
                    <span className="text-muted-foreground">{key}:</span>{' '}
                    {String(log.before?.[key] ?? '—')} →{' '}
                    {String(log.after?.[key] ?? '—')}
                </li>
            ))}
        </ul>
    );
}

export default function CatalogAuditIndex({
    logs,
}: {
    logs: { data: AuditLog[]; links: PaginationLink[] };
}) {
    return (
        <>
            <SeoHead title="Catalog audit" />

            <PagePanel
                eyebrow="Catalog"
                title="Catalog audit"
                description="Changes made by supplier scans, imports, the admin bot and offer choices."
                variant="transparent"
            >
                <div className="flex flex-col gap-6">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>When</TableHead>
                                <TableHead>Source</TableHead>
                                <TableHead>What</TableHead>
                                <TableHead>Change</TableHead>
                                <TableHead>By</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {logs.data.length === 0 ? (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="text-center text-muted-foreground"
                                    >
                                        Nothing recorded yet.
                                    </TableCell>
                                </TableRow>
                            ) : (
                                logs.data.map((log) => (
                                    <TableRow key={log.id}>
                                        <TableCell className="whitespace-nowrap">
                                            {recordedAt.format(
                                                new Date(log.recorded_at),
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant="neutral">
                                                {log.source_label}
                                            </Badge>
                                        </TableCell>
                                        <TableCell>
                                            <div className="font-medium">
                                                {log.subject}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {log.action.replaceAll(
                                                    '_',
                                                    ' ',
                                                )}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            <Changes log={log} />
                                        </TableCell>
                                        <TableCell>
                                            {log.user_name ?? 'System'}
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                    <PaginationLinks
                        links={logs.links}
                        label="Audit log pages"
                    />
                </div>
            </PagePanel>
        </>
    );
}
